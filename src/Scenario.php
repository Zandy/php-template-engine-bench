<?php

declare(strict_types=1);

namespace PhpTemplateBench;

/**
 * Benchmark scenario: one logical template rendered by every engine,
 * with per-engine template sources, shared render data and an escape
 * configuration. Cross-engine byte equality of the output is asserted
 * by the runner (the strongest scope-validity proof available).
 */
final class Scenario
{
    /**
     * @param string $name short machine name (used in tables/checksums)
     * @param string $title human title (zh)
     * @param array<string,string> $templates engine name => template source
     * @param array<string,mixed> $data render variables (identical for all engines)
     * @param bool $autoEscape whether default output escaping is ON
     */
    public function __construct(
        public readonly string $name,
        public readonly string $title,
        public readonly array $templates,
        public readonly array $data,
        public readonly bool $autoEscape,
    ) {
    }

    /** Template source for one engine (falls back to ZPTE source). */
    public function templateFor(string $engineName): string
    {
        if (isset($this->templates[$engineName])) {
            return $this->templates[$engineName];
        }
        // 变体引擎名（Twig-reused / ZPTE-native 等）回退到基础引擎模板
        //（'-' 前缀段）——此前直接回退 ZPTE 模板，Twig-reused 拿到 ZPTE
        // 语法模板渲染出错误内容（口径审计修正）
        $base = strtok($engineName, '-');
        return $this->templates[$base] ?? $this->templates['ZPTE'];
    }

    /**
     * S1 — text-heavy page: static heredoc chunks + one simple loop.
     * Exercises: static output volume, simple loop, escape OFF (ZPTE
     * default; Twig/Smarty/Blade escape but the data contains no
     * special chars so outputs still match byte for byte).
     */
    public static function textPage(int $sizeKB): self
    {
        $parts = array();
        $i = 0;
        while (strlen(implode('', $parts)) < $sizeKB * 1024) {
            $parts[] = '<!--{if $a}--><div class="row' . $i . '"><!--{foreach $items as $it}--><span class="it">{$it}</span><!--{/foreach}--></div><!--{/if}-->';
            $parts[] = str_repeat("静态段落静态段落静态段落静态段落静态段落静态段落\n", 10);
            ++$i;
        }
        $tpl = implode('', $parts);

        return new self(
            'text-page',
            '文本页（静态为主 + 简单循环，转义关）',
            array(
                'ZPTE' => $tpl,
                'Twig' => str_replace(
                    array('<!--{if $a}-->', '<!--{/if}-->', '<!--{foreach $items as $it}-->', '<!--{/foreach}-->', '{$it}'),
                    array('{% if a %}', '{% endif %}', '{% for it in items %}', '{% endfor %}', '{{ it }}'),
                    $tpl
                ),
                'Smarty' => str_replace(
                    array('<!--{if $a}-->', '<!--{/if}-->', '<!--{foreach $items as $it}-->', '<!--{/foreach}-->', '{$it}'),
                    array('{if $a}', '{/if}', '{foreach $items as $it}', '{/foreach}', '{$it}'),
                    $tpl
                ),
                'Blade' => str_replace(
                    array('<!--{if $a}-->', '<!--{/if}-->', '<!--{foreach $items as $it}-->', '<!--{/foreach}-->', '{$it}'),
                    array('@if($a)', '@endif', '@foreach($items as $it)', '@endforeach', '{{ $it }}'),
                    $tpl
                ),
            ),
            array('a' => true, 'items' => array('甲', '乙', '丙', '丁', '戊', '己', '庚', '辛')),
            false
        );
    }

    /**
     * S2 — data-heavy table: 200 product rows, auto_escape ON, field
     * access, filters (upper / number_format), nested if/elseif.
     * Exercises: per-row escaping cost, filter chains, array field
     * access, deep-ish data. 200 rows is a realistic report page.
     */
    public static function dataTable(): self
    {
        $products = array();
        $categories = array('electronics', 'furniture', 'sports', 'books', 'toys');
        for ($i = 0; $i < 200; ++$i) {
            $products[] = array(
                'sku' => 'SKU-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'name' => '商品 ' . ($i + 1) . ' Pro',
                'category' => $categories[$i % 5],
                'price' => round(9.9 + ((($i * 137) % 9000) / 100), 2),
                'stock' => ($i * 17) % 120,
                'featured' => ($i % 9 === 0),
                'html' => ($i === 7) ? '<b>促销</b> & 5折' : '正常',
            );
        }

        $nl = "\n";
        $zpte = '<table><!--{foreach $products as $p}--><!--{if $p[\'stock\'] > 50}--><tr class="high"><!--{elseif $p[\'stock\'] > 10}--><tr class="mid"><!--{else}--><tr class="low"><!--{/if}--><td>{$p[\'sku\']}</td><td>{$p[\'name\']}</td><td>{$p[\'html\']}</td><td>{$p[\'category\']|upper}</td><td>{$p[\'price\']|number_format:2}</td><td>{$p[\'stock\']} 件</td><!--{if $p[\'featured\']}--><td>★ 推荐</td><!--{else}--><td>—</td><!--{/if}--></tr><!--{/foreach}--></table><p>共 {$products|length} 件商品</p>';
        $twig = '<table>{% for p in products %}{% if p.stock > 50 %}<tr class="high">{% elseif p.stock > 10 %}<tr class="mid">{% else %}<tr class="low">{% endif %}<td>{{ p.sku }}</td><td>{{ p.name }}</td><td>{{ p.html }}</td><td>{{ p.category|upper }}</td><td>{{ p.price|number_format(2) }}</td><td>{{ p.stock }} 件</td>{% if p.featured %}<td>★ 推荐</td>{% else %}<td>—</td>{% endif %}</tr>{% endfor %}</table><p>共 {{ products|length }} 件商品</p>';
        $blade = '<table>@foreach($products as $p)@if($p[\'stock\'] > 50)<tr class="high">@elseif($p[\'stock\'] > 10)<tr class="mid">@else<tr class="low">@endif<td>{{ $p[\'sku\'] }}</td><td>{{ $p[\'name\'] }}</td><td>{{ $p[\'html\'] }}</td><td>{{ strtoupper($p[\'category\']) }}</td><td>{{ number_format($p[\'price\'], 2) }}</td><td>{{ $p[\'stock\'] }} 件</td>@if($p[\'featured\'])<td>★ 推荐</td>@else<td>—</td>@endif</tr>@endforeach</table><p>共 {{ count($products) }} 件商品</p>';
        $smarty = '<table>{foreach $products as $p}{if $p.stock > 50}<tr class="high">{elseif $p.stock > 10}<tr class="mid">{else}<tr class="low">{/if}<td>{$p.sku}</td><td>{$p.name}</td><td>{$p.html}</td><td>{$p.category|upper}</td><td>{$p.price|number_format:2}</td><td>{$p.stock} 件</td>{if $p.featured}<td>★ 推荐</td>{else}<td>—</td>{/if}</tr>{/foreach}</table><p>共 {$products|@count} 件商品</p>';
        return new self(
            'data-table',
            '数据表格（200 行商品，转义开 + 过滤器 + 字段访问）',
            array('ZPTE' => $zpte, 'Twig' => $twig, 'Blade' => $blade, 'Smarty' => $smarty),
            array('products' => $products),
            true
        );
    }

    /**
     * S3 — deep nesting: 3-level nested foreach + inner if, loop-else
     * free (kept out: contract is plain nesting). Exercises the block
     * pairing stack and per-level loop bookkeeping.
     */
    public static function deepNest(): self
    {
        $departments = array();
        for ($d = 0; $d < 30; ++$d) {
            $teams = array();
            for ($t = 0; $t < 4; ++$t) {
                $members = array();
                for ($m = 0; $m < 6; ++$m) {
                    $tasks = array();
                    for ($k = 0; $k < 3; ++$k) {
                        $tasks[] = array('title' => '任务-' . $d . '-' . $t . '-' . $m . '-' . $k, 'urgent' => (($d + $t + $m + $k) % 4 === 0));
                    }
                    $members[] = array('name' => '成员' . $m, 'online' => (($d + $m) % 3 !== 0), 'tasks' => $tasks);
                }
                $teams[] = array('name' => '团队-' . $t, 'members' => $members);
            }
            $departments[] = array('name' => '部门-' . $d, 'teams' => $teams);
        }

        $zpte = "<!--{foreach \$departments as \$dept}-->\n<h3>{\$dept['name']}</h3>\n"
            . "<!--{foreach \$dept['teams'] as \$team}-->\n<h4>{\$team['name']}</h4>\n"
            . "<!--{foreach \$team['members'] as \$m}-->\n"
            . "<!--{if \$m['online']}--><span class=\"on\">{\$m['name']}</span><!--{else}--><span class=\"off\">{\$m['name']}</span><!--{/if}-->\n"
            . "<!--{foreach \$m['tasks'] as \$t}--><span class=\"task\">{\$t['title']}<!--{if \$t['urgent']}-->!<!--{/if}--></span><!--{/foreach}-->\n"
            . "<!--{/foreach}-->\n"
            . "<!--{/foreach}-->\n"
            . "<!--{/foreach}-->";
        $twig = '{% for dept in departments %}' . "\n" . '<h3>{{ dept.name }}</h3>' . "\n"
            . '{% for team in dept.teams %}' . "\n" . '<h4>{{ team.name }}</h4>' . "\n"
            . '{% for m in team.members %}' . "\n"
            . '{% if m.online %}<span class="on">{{ m.name }}</span>{% else %}<span class="off">{{ m.name }}</span>{% endif %}' . "\n"
            . '{% for t in m.tasks %}<span class="task">{{ t.title }}{% if t.urgent %}!{% endif %}</span>{% endfor %}' . "\n"
            . '{% endfor %}' . "\n"
            . '{% endfor %}' . "\n"
            . '{% endfor %}';
        $blade = '@foreach($departments as $dept)' . "\n"
            . '<h3>{{ $dept[\'name\'] }}</h3>' . "\n"
            . '@foreach($dept[\'teams\'] as $team)' . "\n"
            . '<h4>{{ $team[\'name\'] }}</h4>' . "\n"
            . '@foreach($team[\'members\'] as $m)' . "\n"
            . '@if($m[\'online\'])<span class="on">{{ $m[\'name\'] }}</span>@else<span class="off">{{ $m[\'name\'] }}</span>@endif' . "\n"
            . '@foreach($m[\'tasks\'] as $t)<span class="task">{{ $t[\'title\'] }}@if($t[\'urgent\'])!@endif</span>@endforeach' . "\n"
            . '@endforeach' . "\n"
            . '@endforeach' . "\n"
            . '@endforeach';
        $smarty = '{foreach $departments as $dept}' . "\n"
            . '<h3>{$dept.name}</h3>' . "\n"
            . '{foreach $dept.teams as $team}' . "\n"
            . '<h4>{$team.name}</h4>' . "\n"
            . '{foreach $team.members as $m}' . "\n"
            . '{if $m.online}<span class="on">{$m.name}</span>{else}<span class="off">{$m.name}</span>{/if}' . "\n"
            . '{foreach $m.tasks as $t}<span class="task">{$t.title}{if $t.urgent}!{/if}</span>{/foreach}' . "\n"
            . '{/foreach}' . "\n"
            . '{/foreach}' . "\n"
            . '{/foreach}';
        return new self(
            'deep-nest',
            '深嵌套（部门→团队→成员→任务，3 层循环 + 内嵌条件）',
            array('ZPTE' => $zpte, 'Twig' => $twig, 'Blade' => $blade, 'Smarty' => $smarty),
            array('departments' => $departments),
            false
        );

        return new self(
            'deep-nest',
            '深嵌套（部门→团队→成员→任务，3 层循环 + 内嵌条件）',
            array('ZPTE' => $zpte, 'Twig' => $twig, 'Blade' => $blade, 'Smarty' => $smarty),
            array('departments' => $departments),
            false
        );
    }
}
