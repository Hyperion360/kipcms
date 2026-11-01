<?php
declare(strict_types=1);

namespace Kip\Cms;

/**
 * Raised for frontmatter the subset parser refuses. Carries file and line so
 * an agent (or cms:validate) can jump straight to the offending line.
 */
final class FrontmatterException extends \RuntimeException
{
    public const CODE = 'KIP_E_FRONTMATTER_SYNTAX';

    public function __construct(
        public readonly string $detail,
        public readonly string $sourceFile,
        public readonly int $lineNo,
        public readonly ?string $hint = null,
    ) {
        $where = ($sourceFile === '' ? 'frontmatter' : $sourceFile) . ':' . $lineNo;
        $msg = self::CODE . " $where: $detail";
        if ($hint !== null) {
            $msg .= " (hint: $hint)";
        }
        parent::__construct($msg);
    }
}
