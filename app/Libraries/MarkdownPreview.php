<?php

declare(strict_types=1);

namespace App\Libraries;

/**
 * The HTML the Markdown editor's Preview tab shows: the rendered body in a
 * .prose-md block, or a quiet "nothing to preview" line for an empty one.
 */
final class MarkdownPreview
{
    public static function html(string $body): string
    {
        helper('tickethub');
        $html = th_markdown($body);

        return $html !== ''
            ? '<div class="prose-md">' . $html . '</div>'
            : '<p class="text-[13px] text-faint italic">' . esc(lang('Common.previewEmpty')) . '</p>';
    }
}
