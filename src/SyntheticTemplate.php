<?php

declare(strict_types=1);

namespace PhpTemplateBench;

/**
 * Synthetic template generator — the same template shape for every
 * engine (if/foreach nesting + variable output + static text), scaled
 * to a target size.
 */
final class SyntheticTemplate
{
    /** Returns the template in ZPTE syntax. */
    public static function generate(int $sizeKB): string
    {
        $parts = array();
        $i = 0;
        while (strlen(implode('', $parts)) < $sizeKB * 1024) {
            $parts[] = '<!--{if $a}--><div class="row' . $i . '"><!--{foreach $items as $it}--><span class="it">{$it}</span><!--{/foreach}--></div><!--{/if}-->';
            $parts[] = str_repeat("静态段落静态段落静态段落静态段落静态段落静态段落\n", 10);
            ++$i;
        }
        return implode('', $parts);
    }

    /** Render data for the template (identical for every engine). */
    public static function data(): array
    {
        return array(
            'a' => true,
            'items' => array('甲', '乙', '丙', '丁', '戊', '己', '庚', '辛'),
        );
    }
}
