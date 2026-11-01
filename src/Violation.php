<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * One validation failure, shaped for agents and humans alike: a stable code,
 * the field, a per-field message, where it lives (file and frontmatter line),
 * and where possible a hint showing the corrected value.
 */
final class Violation implements \Stringable
{
    public function __construct(
        public readonly string $code,
        public readonly string $field,
        public readonly string $message,
        public readonly string $file = '',
        public readonly ?int $line = null,
        public readonly ?string $hint = null,
    ) {
    }

    public function __toString(): string
    {
        $where = $this->file === '' ? '' : $this->file . ($this->line !== null ? ':' . $this->line : '') . ' ';
        $s = $where . $this->code . ' ' . $this->field . ': ' . $this->message;
        return $this->hint !== null ? $s . ' (hint: ' . $this->hint . ')' : $s;
    }

    /** @return array{code: string, field: string, message: string, file: string, line: int|null, hint: string|null} */
    public function toArray(): array
    {
        return ['code' => $this->code, 'field' => $this->field, 'message' => $this->message, 'file' => $this->file, 'line' => $this->line, 'hint' => $this->hint];
    }
}
