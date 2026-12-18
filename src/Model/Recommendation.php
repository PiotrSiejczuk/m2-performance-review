<?php

namespace M2Performance\Model;

class Recommendation
{
    const PRIORITY_HIGH = 3;
    const PRIORITY_MEDIUM = 2;
    const PRIORITY_LOW = 1;

    /** A file, config value or database row proves the condition. */
    const EVIDENCE_DETECTED = 'detected';
    /** A pattern matched; a human must confirm. */
    const EVIDENCE_HEURISTIC = 'heuristic';
    /** Nothing was inspected: a generic reminder, never scored. */
    const EVIDENCE_CHECKLIST = 'checklist';

    private string $area;
    private string $title;
    private int $priority;
    private string $details;
    private ?string $explanation;
    private array $files = [];
    private array $metadata = [];
    private ?string $ruleId;
    private string $evidence;

    public function __construct(
        string $area,
        string $title,
        int $priority,
        string $details,
        ?string $explanation = null,
        array $files = [],
        array $metadata = [],
        ?string $ruleId = null,
        string $evidence = self::EVIDENCE_DETECTED
    ) {
        if (in_array($evidence, [self::EVIDENCE_DETECTED, self::EVIDENCE_HEURISTIC, self::EVIDENCE_CHECKLIST], true) === false) {
            throw new \InvalidArgumentException(sprintf('Unknown evidence class "%s"', $evidence));
        }

        $this->area = $area;
        $this->title = $title;
        $this->priority = $priority;
        $this->details = $details;
        $this->explanation = $explanation;
        $this->files = $files;
        $this->metadata = $metadata;
        $this->ruleId = $ruleId;
        $this->evidence = $evidence;
    }

    /**
     * Stable identifier used by baselines and SARIF: the explicit rule ID, else the legacy
     * metadata "check_id", else "m2perf.<area>.<title slug>" (the scheme SARIF used before rule IDs).
     */
    public function getRuleId(): string
    {
        if ($this->ruleId !== null && $this->ruleId !== '') {
            return $this->ruleId;
        }

        $checkId = $this->metadata['check_id'] ?? null;
        if (is_string($checkId) === true && $checkId !== '') {
            return $checkId;
        }

        $slug = strtolower((string)preg_replace('/[^a-zA-Z0-9]+/', '-', $this->title));

        return 'm2perf.' . $this->area . '.' . trim($slug, '-');
    }

    public function getEvidence(): string
    {
        return $this->evidence;
    }

    public function isChecklist(): bool
    {
        return $this->evidence === self::EVIDENCE_CHECKLIST;
    }

    public function getArea(): string
    {
        return $this->area;
    }

    public function getTitle(): string
    {
        return $this->title;
    }

    public function getPriority(): int
    {
        return $this->priority;
    }

    public function getDetails(): string
    {
        return $this->details;
    }

    /**
     * Alias for getTitle(); some callers (GenerateCommand, InfrastructureGenerator)
     * use the legacy getMessage() name.
     */
    public function getMessage(): string
    {
        return $this->getTitle();
    }

    /**
     * Alias for getDetails(); legacy callers use the singular getDetail().
     */
    public function getDetail(): string
    {
        return $this->getDetails();
    }

    public function getExplanation(): ?string
    {
        return $this->explanation;
    }

    public function getFiles(): array
    {
        return $this->files;
    }

    public function hasFiles(): bool
    {
        return !empty($this->files);
    }

    public function getMetadata(): array
    {
        return $this->metadata;
    }

    public function hasMetadata(): bool
    {
        return !empty($this->metadata);
    }
}
