<?php

declare(strict_types=1);

namespace M2Performance\Service;

/**
 * The account PHP-FPM serves Magento as, and what that account may write.
 *
 * File-permission findings must be evaluated for this account. is_writable()
 * answers for whoever runs the CLI - often root or the deploy user - which
 * reported every directory as writable on hosts where PHP-FPM runs as a
 * separate, restricted user (GitHub issue #8).
 *
 * Resolution order: explicit --php-user / "php_user" in .m2perf.json, running
 * php-fpm workers, php-fpm pool configuration. When none yields exactly one
 * user, the CLI user is used as a labelled fallback.
 */
final class WebServerUser
{
    /** Pool directories of common distributions, control panels and the official Docker image. */
    private const POOL_CONFIG_GLOBS = [
        '/etc/php/*/fpm/pool.d/*.conf',
        '/etc/php-fpm.d/*.conf',
        '/usr/local/etc/php-fpm.d/*.conf',
        '/etc/opt/remi/php*/php-fpm.d/*.conf',
        '/opt/plesk/php/*/etc/php-fpm.d/*.conf',
        '/opt/cpanel/ea-php*/root/etc/php-fpm.d/*.conf',
    ];

    private function __construct(
        private readonly ?string $name,
        private readonly ?int $uid,
        private readonly ?int $gid,
        private readonly string $source,
        private readonly bool $isFallback
    ) {
    }

    public static function resolve(?string $explicitName): self
    {
        if (function_exists('posix_getpwnam') === false) {
            return new self(null, null, null, 'posix extension not available', true);
        }

        if ($explicitName !== null && trim($explicitName) !== '') {
            return self::fromName(trim($explicitName), 'configured')
                ?? self::cliUser(sprintf('configured user "%s" does not exist on this host', trim($explicitName)));
        }

        $workerUsers = self::workerUsers();
        if (count($workerUsers) === 1) {
            $user = self::fromName($workerUsers[0], 'running php-fpm workers');
            if ($user !== null) {
                return $user;
            }
        }

        $poolUsers = self::poolUsers();
        if (count($poolUsers) === 1) {
            $user = self::fromName($poolUsers[0], 'php-fpm pool configuration');
            if ($user !== null) {
                return $user;
            }
        }

        $candidates = array_values(array_unique(array_merge($workerUsers, $poolUsers)));
        $reason = count($candidates) > 1
            ? 'several PHP-FPM users found: ' . implode(', ', $candidates)
            : 'no PHP-FPM workers or pool configuration visible';

        return self::cliUser($reason);
    }

    public function getName(): string
    {
        return $this->name ?? 'current CLI user';
    }

    public function getGroupName(): ?string
    {
        if ($this->gid === null || function_exists('posix_getgrgid') === false) {
            return null;
        }
        $group = posix_getgrgid($this->gid);

        return is_array($group) === true ? (string)$group['name'] : null;
    }

    /** True when the PHP-FPM user could not be determined and the CLI user stands in. */
    public function isFallback(): bool
    {
        return $this->isFallback;
    }

    public function isRoot(): bool
    {
        return $this->uid === 0;
    }

    /** Human-readable subject for finding details, e.g. "www-data (running php-fpm workers)". */
    public function describe(): string
    {
        return $this->isFallback === true
            ? sprintf('%s (CLI user - PHP-FPM user not determined: %s)', $this->getName(), $this->source)
            : sprintf('%s (%s)', $this->getName(), $this->source);
    }

    /**
     * Whether this user may write $path, from owner, group and mode bits. With
     * $checkAcl, POSIX ACL entries are honoured when getfacl is installed (one
     * process per call, so only use it for a handful of paths).
     */
    public function canWrite(string $path, bool $checkAcl = false): bool
    {
        if ($this->uid === null) {
            return is_writable($path);
        }
        if ($this->uid === 0) {
            return true;
        }

        $stat = @stat($path);
        if ($stat === false) {
            return false;
        }

        if ($checkAcl === true) {
            $aclVerdict = $this->aclAllowsWrite($path, (int)$stat['uid']);
            if ($aclVerdict !== null) {
                return $aclVerdict;
            }
        }

        $mode = (int)$stat['mode'];
        if ((int)$stat['uid'] === $this->uid) {
            return ($mode & 0200) !== 0;
        }
        if ($this->isInGroup((int)$stat['gid']) === true) {
            return ($mode & 0020) !== 0;
        }

        return ($mode & 0002) !== 0;
    }

    private static function fromName(string $name, string $source): ?self
    {
        $info = posix_getpwnam($name);
        if (is_array($info) === false) {
            return null;
        }

        return new self($name, (int)$info['uid'], (int)$info['gid'], $source, false);
    }

    private static function cliUser(string $reason): self
    {
        $uid = posix_geteuid();
        $info = posix_getpwuid($uid);
        $name = is_array($info) === true ? (string)$info['name'] : (string)$uid;

        return new self($name, $uid, posix_getegid(), $reason, true);
    }

    /**
     * Users of running php-fpm processes. ps prints uids because user names
     * longer than 8 characters are truncated in the "user" column.
     *
     * @return string[]
     */
    private static function workerUsers(): array
    {
        $result = SafeExec::run('ps -eo uid=,comm= 2>/dev/null', 5);
        $users = [];
        foreach ($result['output'] as $line) {
            if (preg_match('/^\s*(\d+)\s+(php-fpm\S*)/', $line, $match) !== 1 || $match[1] === '0') {
                continue;
            }
            $info = posix_getpwuid((int)$match[1]);
            $users[] = is_array($info) === true ? (string)$info['name'] : $match[1];
        }

        return array_values(array_unique($users));
    }

    /**
     * "user =" per pool. Files of one directory are read in include order, so a
     * later file overriding the same [pool] wins - as it does in php-fpm.
     *
     * @return string[]
     */
    private static function poolUsers(): array
    {
        $pools = [];
        foreach (self::POOL_CONFIG_GLOBS as $pattern) {
            $files = glob($pattern);
            foreach ($files === false ? [] : $files as $file) {
                $lines = @file($file, FILE_IGNORE_NEW_LINES);
                $section = 'global';
                foreach ($lines === false ? [] : $lines as $line) {
                    if (preg_match('/^\s*\[([^\]]+)\]/', $line, $match) === 1) {
                        $section = trim($match[1]);
                    } elseif (preg_match('/^\s*user\s*=\s*"?([^";\s]+)"?/', $line, $match) === 1
                        && str_contains($match[1], '$') === false
                    ) {
                        $pools[dirname($file) . '|' . $section] = $match[1];
                    }
                }
            }
        }

        return array_values(array_unique(array_diff($pools, ['root'])));
    }

    private function isInGroup(int $gid): bool
    {
        if ($gid === $this->gid) {
            return true;
        }
        $group = function_exists('posix_getgrgid') === true ? posix_getgrgid($gid) : false;

        return is_array($group) === true && in_array($this->name, $group['members'] ?? [], true) === true;
    }

    /**
     * POSIX ACL check (owner entry, named user entry, any matching group entry,
     * other; named and group entries limited by the mask). Returns null when
     * getfacl is unavailable or the path has no extended ACL, so mode bits decide.
     */
    private function aclAllowsWrite(string $path, int $ownerUid): ?bool
    {
        $result = SafeExec::run('getfacl -cp ' . escapeshellarg($path) . ' 2>/dev/null', 3);
        if ($result['exit_code'] !== 0 || $result['output'] === []) {
            return null;
        }

        $entries = [];
        foreach ($result['output'] as $line) {
            if (preg_match('/^(user|group|mask|other):([^:]*):([rwx-]{3})/', trim($line), $match) === 1) {
                $entries[] = ['type' => $match[1], 'qualifier' => $match[2], 'write' => $match[3][1] === 'w'];
            }
        }

        $mask = null;
        foreach ($entries as $entry) {
            if ($entry['type'] === 'mask') {
                $mask = $entry['write'];
            }
        }
        if ($mask === null) {
            return null;
        }

        if ($ownerUid === $this->uid) {
            foreach ($entries as $entry) {
                if ($entry['type'] === 'user' && $entry['qualifier'] === '') {
                    return $entry['write'];
                }
            }
        }

        foreach ($entries as $entry) {
            if ($entry['type'] === 'user' && $entry['qualifier'] === $this->name) {
                return $entry['write'] && $mask;
            }
        }

        $matchedGroup = false;
        foreach ($entries as $entry) {
            if ($entry['type'] !== 'group') {
                continue;
            }
            $gid = $entry['qualifier'] === '' ? (int)@filegroup($path) : $this->groupId($entry['qualifier']);
            if ($gid !== null && $this->isInGroup($gid) === true) {
                $matchedGroup = true;
                if ($entry['write'] === true && $mask === true) {
                    return true;
                }
            }
        }
        if ($matchedGroup === true) {
            return false;
        }

        foreach ($entries as $entry) {
            if ($entry['type'] === 'other') {
                return $entry['write'];
            }
        }

        return null;
    }

    private function groupId(string $groupName): ?int
    {
        if (ctype_digit($groupName) === true) {
            return (int)$groupName;
        }
        $group = function_exists('posix_getgrnam') === true ? posix_getgrnam($groupName) : false;

        return is_array($group) === true ? (int)$group['gid'] : null;
    }
}
