<?php

namespace wedevstudios\quickseo\import;

/**
 * What came of an import, or what would come of it: how many things there are in each part, what became of them, and
 * what somebody has to look at.
 */
final class Report
{
    /** It wasn't there, and is now. */
    public const NEW = 'new';
    /** Something else was there, and was replaced. */
    public const REPLACED = 'replaced';
    /** It's there already. */
    public const SAME = 'same';
    /** Something else is there, and stays. */
    public const KEPT = 'kept';
    /** It can't be brought over. A note says why. */
    public const LEFT = 'left';

    public const OUTCOMES = [self::NEW, self::REPLACED, self::KEPT, self::SAME, self::LEFT];

    private const MAX_NOTES = 100;
    private const MAX_SUBJECTS = 20;
    private const MAX_CODE = 300;

    /** @var array<string, array<string, int>> By part and outcome */
    private array $counts = [];

    /** @var array<string, array{part: string, message: string, count: int, subjects: string[], isCode?: bool}> */
    private array $notes = [];

    /** @var array<string, int> How many outcomes a part will have, where that's known */
    private array $expected = [];

    public function count(string $part, string $outcome, int $number = 1): void
    {
        $this->counts[$part][$outcome] = ($this->counts[$part][$outcome] ?? 0) + $number;
    }

    public function expect(string $part, int $number): void
    {
        $this->expected[$part] = $number;
    }

    /**
     * How much of a part is done, from 0 to 1.
     */
    public function share(string $part): float
    {
        return ($this->expected[$part] ?? 0) > 0 ? min(1, $this->total($part) / $this->expected[$part]) : 0;
    }

    /**
     * @param string $subject What it's about, such as a page's title
     * @param string $code The code it's about, to show next to that
     */
    public function note(string $part, string $message, string $subject = '', string $code = ''): void
    {
        $key = "$part $message";
        if (!isset($this->notes[$key]) && count($this->notes) >= self::MAX_NOTES) {
            return;
        }
        $this->notes[$key] ??= ['part' => $part, 'message' => $message, 'count' => 0, 'subjects' => []];
        $this->notes[$key]['count']++;
        $subject = mb_strimwidth($subject, 0, 120, '…');
        if ($code !== '') {
            $subject .= ': ' . mb_strimwidth((string)preg_replace('/\s+/', ' ', $code), 0, self::MAX_CODE, '…');
            $this->notes[$key]['isCode'] = true;
        }
        if ($subject !== '' && count($this->notes[$key]['subjects']) < self::MAX_SUBJECTS && !in_array($subject, $this->notes[$key]['subjects'], true)) {
            $this->notes[$key]['subjects'][] = $subject;
        }
    }

    /**
     * The one outcome of something that has several values.
     *
     * @param string[] $outcomes
     */
    public static function of(array $outcomes): ?string
    {
        foreach ([self::NEW, self::REPLACED, self::KEPT, self::SAME, self::LEFT] as $outcome) {
            if (in_array($outcome, $outcomes, true)) {
                return $outcome;
            }
        }

        return null;
    }

    /**
     * @return array<string, int> By outcome, all of them
     */
    public function counts(string $part): array
    {
        return array_replace(array_fill_keys(self::OUTCOMES, 0), $this->counts[$part] ?? []);
    }

    public function total(string $part): int
    {
        return array_sum($this->counts[$part] ?? []);
    }

    /**
     * Whether an import would change something, or has.
     */
    public function hasChanges(): bool
    {
        foreach ($this->counts as $counts) {
            if (($counts[self::NEW] ?? 0) + ($counts[self::REPLACED] ?? 0) > 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether nothing at all could be imported.
     */
    public function isUnusable(): bool
    {
        $counts = array_merge(...array_map(static fn(array $counts): array => array_keys(array_filter($counts)), array_values($this->counts)));

        return array_unique($counts) === [self::LEFT];
    }

    /**
     * @return array<int, array{part: string, message: string, count: int, subjects: string[], isCode?: bool}>
     */
    public function notes(): array
    {
        return array_values($this->notes);
    }

    /**
     * @return array{counts: array<string, array<string, int>>, expected: array<string, int>, notes: array<int, array{part: string, message: string, count: int, subjects: string[], isCode?: bool}>}
     */
    public function toArray(): array
    {
        return ['counts' => $this->counts, 'expected' => $this->expected, 'notes' => $this->notes()];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function from(array $data): self
    {
        $report = new self();
        $report->counts = $data['counts'] ?? [];
        $report->expected = $data['expected'] ?? [];
        foreach ($data['notes'] ?? [] as $note) {
            $report->notes["$note[part] $note[message]"] = $note;
        }

        return $report;
    }
}
