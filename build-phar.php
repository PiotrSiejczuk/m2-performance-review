<?php
// Debug build script to identify PHAR building issues
// Usage: php -d phar.readonly=0 build-phar-debug.php

$binDir  = __DIR__ . '/bin';
$pharFile = $binDir . '/m2-performance.phar';

fwrite(STDOUT, "=== DEBUG PHAR BUILD ===\n\n");

// Check phar.readonly
if (ini_get('phar.readonly')) {
    fwrite(STDERR, "Error: phar.readonly is enabled\n");
    exit(1);
}

// Ensure bin directory exists
if (!is_dir($binDir)) {
    mkdir($binDir, 0755, true);
}

// Remove old PHAR
if (file_exists($pharFile)) {
    unlink($pharFile);
}

// Check for problematic files
fwrite(STDOUT, "Checking source files...\n");
$problematicFiles = [];
$sourceFiles = [
    'src/ToolVersion.php',
    'src/Command/McpServerCommand.php',
    'src/Command/BaselineCommand.php',
    'src/Service/AnalysisRunner.php',
    'src/Command/MonitorCommand.php',
    'src/Command/CacheMonitorCommand.php',
    'src/Command/SelfUpdateCommand.php',
    'src/Service/CacheMetricsService.php',
    'src/Service/UpdateChecker.php',
    'src/Service/VarnishCommandGenerator.php',
    'src/Analyzer/VarnishPerformanceAnalyzer.php'
];

foreach ($sourceFiles as $file) {
    if (!file_exists($file)) {
        fwrite(STDERR, "❌ Missing: $file\n");
        $problematicFiles[] = $file;
    } else {
        $size = filesize($file);
        $content = file_get_contents($file);
        
        // Check for BOM
        if (substr($content, 0, 3) === "\xEF\xBB\xBF") {
            fwrite(STDERR, "❌ BOM detected in: $file\n");
            $problematicFiles[] = $file;
        }
        
        // Check for null bytes
        if (strpos($content, "\0") !== false) {
            fwrite(STDERR, "❌ Null bytes in: $file\n");
            $problematicFiles[] = $file;
        }
        
        // Check syntax
        $output = [];
        $return = 0;
        exec('php -l ' . escapeshellarg($file) . ' 2>&1', $output, $return);
        if ($return !== 0) {
            fwrite(STDERR, "❌ Syntax error in: $file\n");
            fwrite(STDERR, "   " . implode("\n   ", $output) . "\n");
            $problematicFiles[] = $file;
        } else {
            fwrite(STDOUT, "✓ OK: $file ($size bytes)\n");
        }
    }
}

if (!empty($problematicFiles)) {
    fwrite(STDERR, "\n⚠️  Found " . count($problematicFiles) . " problematic files. Fix these before building.\n");
    exit(1);
}

fwrite(STDOUT, "\nAll source files OK. Building PHAR...\n");

try {
    $phar = new Phar($pharFile, 0, 'm2-performance.phar');
    
    // Disable compression initially
    $phar->startBuffering();
    
    // Add files one by one with verification
    $fileCount = 0;
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator(__DIR__, RecursiveDirectoryIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    
    foreach ($iterator as $file) {
        if ($file->isFile() && preg_match('/\.(php|bash|fish|zsh)$/', $file->getFilename())) {
            $relativePath = str_replace(__DIR__ . '/', '', $file->getPathname());
            
            // Skip build scripts and test files
            if (preg_match('/(build-phar|test|Test|\.git)/i', $relativePath)) {
                continue;
            }
            
            try {
                // Read file content
                $content = file_get_contents($file->getPathname());
                
                // Add to PHAR
                $phar->addFromString($relativePath, $content);
                $fileCount++;
                
                if ($fileCount % 50 === 0) {
                    fwrite(STDOUT, "Added $fileCount files...\n");
                }
                
            } catch (Exception $e) {
                fwrite(STDERR, "❌ Error adding $relativePath: " . $e->getMessage() . "\n");
            }
        }
    }
    
    fwrite(STDOUT, "Added $fileCount files total\n");
    
    // Create stub
    $stub = <<<'STUB'
#!/usr/bin/env php
<?php
if (PHP_SAPI !== 'cli') {
    exit('This tool must be run from the command line.' . PHP_EOL);
}
Phar::mapPhar('m2-performance.phar');
require 'phar://m2-performance.phar/vendor/autoload.php';
require 'phar://m2-performance.phar/src/index.php';
__HALT_COMPILER();
STUB;
    
    $phar->setStub($stub);

    // Shown by --version ("built: ..."); ToolVersion stays the single version source
    require_once __DIR__ . '/src/ToolVersion.php';
    $phar->setMetadata([
        'version' => \M2Performance\ToolVersion::VERSION,
        'build_date' => gmdate('Y-m-d H:i:s') . ' UTC',
    ]);
    
    // Stop buffering WITHOUT compression first
    $phar->stopBuffering();
    
    fwrite(STDOUT, "\nVerifying PHAR...\n");
    
    // Verify the PHAR
    $testPhar = new Phar($pharFile);
    $verified = true;
    
    // Check critical files
    $criticalFiles = [
        'src/Command/MonitorCommand.php',
        'src/Command/M2PerformanceCommand.php',
        'src/Application.php',
        'vendor/autoload.php'
    ];
    
    foreach ($criticalFiles as $file) {
        if (isset($testPhar[$file])) {
            fwrite(STDOUT, "✓ Found: $file\n");
        } else {
            fwrite(STDERR, "❌ Missing: $file\n");
            $verified = false;
        }
    }
    
    if ($verified) {
        // Now try compression
        fwrite(STDOUT, "\nCompressing PHAR...\n");
        try {
            if (Phar::canCompress(Phar::GZ)) {
                $phar->compressFiles(Phar::GZ);
                fwrite(STDOUT, "✓ Compressed with GZ\n");
            }
        } catch (Exception $e) {
            fwrite(STDERR, "⚠️  Compression failed: " . $e->getMessage() . "\n");
            fwrite(STDERR, "   PHAR will work without compression\n");
        }
        
        // Make executable
        chmod($pharFile, 0755);
        
        $size = round(filesize($pharFile) / 1024 / 1024, 2);
        fwrite(STDOUT, "\n✅ PHAR created successfully: $pharFile ({$size} MB)\n");

        // NOTE: M2 Health Check (formerly M2 Performance Review Tool) ships the same bytes under two
        // names. The PHAR maps a fixed alias, so it does not depend on its file name, and existing
        // installs keep updating m2-performance.phar in place.
        $healthCheckPhar = $binDir . '/m2-health-check.phar';
        if (!copy($pharFile, $healthCheckPhar)) {
            fwrite(STDERR, "❌ Could not create $healthCheckPhar\n");
            exit(1);
        }
        chmod($healthCheckPhar, 0755);

        // One checksum file per PHAR, consumed by self-update (release asset or raw tagged file).
        // NOTE: both files list both names. Clients up to 1.0.5 take the first .phar and the first .sha256 of a
        // release and need a manifest line naming that PHAR, so this keeps every pairing valid whatever order
        // GitHub returns the assets in. The bytes are identical, so the hash is the same.
        $hash = hash_file('sha256', $pharFile);
        $manifest = $hash . '  ' . basename($pharFile) . "\n" . $hash . '  ' . basename($healthCheckPhar) . "\n";
        foreach ([$pharFile, $healthCheckPhar] as $builtPhar) {
            $checksumFile = $builtPhar . '.sha256';
            file_put_contents($checksumFile, $manifest);
            fwrite(STDOUT, "✅ SHA-256 written: $checksumFile\n");
        }

        // Test execution under both names
        $executionFailed = false;
        foreach ([$pharFile, $healthCheckPhar] as $builtPhar) {
            fwrite(STDOUT, "\nTesting PHAR execution (" . basename($builtPhar) . ")...\n");
            $output = [];
            $return = 0;
            exec('php ' . escapeshellarg($builtPhar) . ' --version 2>&1', $output, $return);

            if ($return === 0) {
                fwrite(STDOUT, "✅ Execution test passed\n");
                fwrite(STDOUT, "   " . implode("\n   ", $output) . "\n");
            } else {
                $executionFailed = true;
                fwrite(STDERR, "❌ Execution test failed\n");
                fwrite(STDERR, "   " . implode("\n   ", $output) . "\n");
            }
        }
        if ($executionFailed) {
            exit(1);
        }
    } else {
        fwrite(STDERR, "\n❌ PHAR verification failed\n");
        exit(1);
    }
    
} catch (Exception $e) {
    fwrite(STDERR, "\n❌ Build failed: " . $e->getMessage() . "\n");
    fwrite(STDERR, "Stack trace:\n" . $e->getTraceAsString() . "\n");
    exit(1);
}

/**
 * Updated PHAR File Generation
 *
 * #1: composer dump-autoload --optimize
 * #2: php -d phar.readonly=0 build-phar.php
 */