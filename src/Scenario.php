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

    /**
     * S4 — 真实页面形态：导航/文章流/表单/页脚组合，转义开启（数据含
     * &lt;&gt;&amp; 特殊字符——转义管线进口径），number_format 过滤器，
     * 100KB 级长正文。结构贴近真实站点页面（区别于合成 text-page 的
     * 单一重复形态）。模板串一律单引号形态（{$...} 占位不被 PHP 插值）。
     */
    public static function realPage(int $sizeKB): self
    {
        $articles = array();
        $i = 0;
        $bodyUnit = '<p>正文段落：包含中文与 English 混排、标点符号与数字 1234567890，'
            . '以及需要转义的特殊字符 &lt; 尖括号 &amp; 和 &gt; 闭尖括号。</p>'
            . '<p>第二段落：章节内容复述与要点总结，列表项一、列表项二、列表项三，'
            . '以及跨行的长句内容用于填充真实页面体积与渲染工作量。</p>';
        while (strlen(implode('', array_column($articles, 'body'))) < $sizeKB * 1024) {
            $articles[] = array(
                'id' => 'a-' . str_pad((string) $i, 4, '0', STR_PAD_LEFT),
                'title' => '文章标题 ' . ($i + 1) . '：观点与评述 &lt;含转义字符&gt; &amp; 补充',
                'body' => $bodyUnit . str_repeat($bodyUnit, 1 + ($i % 3)),
                'price' => round(19.9 + ((($i * 211) % 9000) / 100), 2),
                'featured' => ($i % 7 === 0),
            );
            ++$i;
        }
        $nav = array(
            array('href' => '/', 'label' => '首页'),
            array('href' => '/articles', 'label' => '文章'),
            array('href' => '/topics', 'label' => '专题'),
            array('href' => '/about', 'label' => '关于'),
        );
        $articleCount = count($articles);

        $zpte = '<!doctype html><html><head><meta charset="utf-8"><title>真实页面形态 — {$year}</title></head><body>'
            . '<header><h1>站点名称 {$year}</h1><!--{foreach $nav as $n}--><a href="{$n[\'href\']}">{$n[\'label\']}</a><!--{/foreach}--></header>'
            . '<main><!--{foreach $articles as $a}--><article id="{$a[\'id\']}"><h2>{$a[\'title\']}</h2><div class="body">{$a[\'body\']}</div>'
            . '<p class="meta">定价 {$a[\'price\']|number_format:2} 元<!--{if $a[\'featured\']}--><strong>精选</strong><!--{/if}--></p></article><!--{/foreach}--></main>'
            . '<form><label>邮箱 <input type="text" name="email" value="user@example.com"></label>'
            . '<label>昵称 <input type="text" name="name" value="访问者 &amp; 朋友"></label>'
            . '<button type="submit">订阅</button></form>'
            . '<footer><p>© {$year} 站点名称 · 共 ' . $articleCount . ' 篇文章</p></footer></body></html>';
        $twig = '<!doctype html><html><head><meta charset="utf-8"><title>真实页面形态 — {{ year }}</title></head><body>'
            . '<header><h1>站点名称 {{ year }}</h1>{% for n in nav %}<a href="{{ n.href }}">{{ n.label }}</a>{% endfor %}</header>'
            . '<main>{% for a in articles %}<article id="{{ a.id }}"><h2>{{ a.title }}</h2><div class="body">{{ a.body }}</div>'
            . '<p class="meta">定价 {{ a.price|number_format(2) }} 元{% if a.featured %}<strong>精选</strong>{% endif %}</p></article>{% endfor %}</main>'
            . '<form><label>邮箱 <input type="text" name="email" value="user@example.com"></label>'
            . '<label>昵称 <input type="text" name="name" value="访问者 &amp; 朋友"></label>'
            . '<button type="submit">订阅</button></form>'
            . '<footer><p>© {{ year }} 站点名称 · 共 ' . $articleCount . ' 篇文章</p></footer></body></html>';
        $blade = '<!doctype html><html><head><meta charset="utf-8"><title>真实页面形态 — {{ $year }}</title></head><body>'
            . '<header><h1>站点名称 {{ $year }}</h1>@foreach($nav as $n)<a href="{{ $n[\'href\'] }}">{{ $n[\'label\'] }}</a>@endforeach</header>'
            . '<main>@foreach($articles as $a)<article id="{{ $a[\'id\'] }}"><h2>{{ $a[\'title\'] }}</h2><div class="body">{{ $a[\'body\'] }}</div>'
            . '<p class="meta">定价 {{ number_format($a[\'price\'], 2) }} 元@if($a[\'featured\'])<strong>精选</strong>@endif</p></article>@endforeach</main>'
            . '<form><label>邮箱 <input type="text" name="email" value="user@example.com"></label>'
            . '<label>昵称 <input type="text" name="name" value="访问者 &amp; 朋友"></label>'
            . '<button type="submit">订阅</button></form>'
            . '<footer><p>© {{ $year }} 站点名称 · 共 ' . $articleCount . ' 篇文章</p></footer></body></html>';
        $smarty = '<!doctype html><html><head><meta charset="utf-8"><title>真实页面形态 — {$year}</title></head><body>'
            . '<header><h1>站点名称 {$year}</h1>{foreach $nav as $n}<a href="{$n.href}">{$n.label}</a>{/foreach}</header>'
            . '<main>{foreach $articles as $a}<article id="{$a.id}"><h2>{$a.title}</h2><div class="body">{$a.body}</div>'
            . '<p class="meta">定价 {$a.price|number_format:2} 元{if $a.featured}<strong>精选</strong>{/if}</p></article>{/foreach}</main>'
            . '<form><label>邮箱 <input type="text" name="email" value="user@example.com"></label>'
            . '<label>昵称 <input type="text" name="name" value="访问者 &amp; 朋友"></label>'
            . '<button type="submit">订阅</button></form>'
            . '<footer><p>© {$year} 站点名称 · 共 ' . $articleCount . ' 篇文章</p></footer></body></html>';
        return new self(
            'real-page',
            '真实页面形态（导航/文章流/表单/页脚，转义开 + 特殊字符 + number_format，长正文）',
            array('ZPTE' => $zpte, 'Twig' => $twig, 'Blade' => $blade, 'Smarty' => $smarty),
            array(
                'year' => '2026',
                'nav' => $nav,
                'articles' => $articles,
            ),
            true
        );
    }

    /**
     * S5 — 片段缓存能力对比（ZPTE 专属能力口径）：页面含两个 cache 块
     * （导航 + 正文），ZPTE 经 fragment-cache 插件缓存块内容——首轮编译
     * + 存储后，计时轮次为片段命中渲染；竞对以无缓存指令的等价模板
     * 常规渲染（其原生无同款片段缓存标签——能力差异如实呈列，输出
     * 逐字节一致）。模板串单引号形态（{$tailNote} 占位不被 PHP 插值）。
     */
    public static function fragmentPage(): self
    {
        $sections = array();
        for ($i = 0; $i < 40; ++$i) {
            $sections[] = '<section id="s' . $i . '"><h3>板块 ' . ($i + 1) . '</h3>'
                . str_repeat('<p>板块内容段落：片段命中渲染路径与全页渲染的差异在此场景中量化。</p>', 6)
                . '</section>';
        }
        $bodyHtml = implode('', $sections);
        $navHtml = '<ul class="nav">'
            . '<li><a href="/">首页</a></li><li><a href="/list">列表</a></li>'
            . '<li><a href="/detail">详情</a></li><li><a href="/about">关于</a></li></ul>';
        $tail = '<p class="tail">尾部内容 {$tailNote}</p>';

        $plain = '<div class="page">' . $navHtml . '<div class="body">' . $bodyHtml . '</div>' . $tail . '</div>';
        $zpte = '<div class="page"><!--{cache key="exp-nav" time="3600"}-->' . $navHtml . '<!--{/cache}-->'
            . '<div class="body"><!--{cache key="exp-body" time="3600"}-->' . $bodyHtml . '<!--{/cache}--></div>'
            . $tail . '</div>';

        return new self(
            'fragment-page',
            '片段缓存能力对比（cache 块 ×2，转义关，40KB 级板块）',
            array('ZPTE' => $zpte, 'Blade' => $plain, 'Smarty' => $plain, 'Twig' => $plain),
            array('tailNote' => '片段命中口径', 'a' => true, 'items' => array('甲', '乙')),
            false
        );
    }
}
