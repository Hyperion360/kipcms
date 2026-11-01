<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Collect-all-then-cap: violations from every file are gathered in one pass,
 * deduplicated by root cause (code, file, field, message), held up to $collect,
 * and displayed up to $show. Never fail-fast.
 */
final class ValidationReport
{
    /** @var list<Violation> */
    private array $held = [];
    private int $total = 0;
    /** @var array<string, true> */
    private array $seen = [];

    public function __construct(private readonly int $collect = 50, private readonly int $show = 10)
    {
    }

    /**
     * @param iterable<Violation> $violations
     */
    public function add(iterable $violations): self
    {
        foreach ($violations as $v) {
            $key = $v->code . "\0" . $v->file . "\0" . $v->field . "\0" . $v->message;
            if (isset($this->seen[$key])) {
                continue;
            }
            $this->seen[$key] = true;
            $this->total++;
            if (count($this->held) < $this->collect) {
                $this->held[] = $v;
            }
        }
        return $this;
    }

    /**
     * Everything held (at most the collect cap).
     *
     * @return list<Violation>
     */
    public function collected(): array
    {
        return $this->held;
    }

    /**
     * What a screen or CLI prints first.
     *
     * @return list<Violation>
     */
    public function shown(): array
    {
        return array_slice($this->held, 0, $this->show);
    }

    /** Distinct violations seen, including any beyond the collect cap. */
    public function total(): int
    {
        return $this->total;
    }

    /** How many distinct violations are not in shown(). */
    public function hidden(): int
    {
        return $this->total - count($this->shown());
    }

    public function isEmpty(): bool
    {
        return $this->total === 0;
    }
}
