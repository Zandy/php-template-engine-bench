[中文](README.zh-CN.md) | [English](README.md)

# PHP Template Engine Bench（中文版）

一个公平、可复现的 PHP 模板引擎基准测试工具——编译与渲染双口径、
生产模式口径、跨引擎输出一致性校验。

为衡量 [ZPTE](https://github.com/Zandy/php-template-engine) 与主流引擎
（Twig / Smarty / Blade）而生，且设计为可扩展：给你的引擎写一个适配器，
就能跑同样的场景。

英文文档：[README.md](README.md)

## 被测引擎

| 引擎 | 测试时版本 | 适配器 |
|---|---|---|
| ZPTE | 1.18+ | `src/Engines/ZpteEngine.php` |
| Twig | 3.31.1 | `src/Engines/TwigEngine.php` |
| Smarty | 5.9.1 | `src/Engines/SmartyEngine.php` |
| Blade（illuminate/view） | 13.45.0 | `src/Engines/BladeEngine.php` |

竞品均为发布结果时的最新稳定版（每次发布结果前用 `composer outdated`
重新核对）。

## 场景

| 场景 | 锻炼的路径 | 渲染数据 |
|---|---|---|
| `text-page` | 200KB 静态为主页面 + 简单循环——"静态文档"形态 | 8 项 |
| `data-table` | 200 行商品表格——auto_escape 开、过滤器链、字段访问 | 200 个实体 |
| `deep-nest` | 3 层嵌套循环（部门→团队→成员→任务）+ 内嵌条件 | 30×4×6×3 树 |

每个场景 1:1 翻译为各引擎语法。运行器强制**跨引擎输出一致性校验**：
去除空白后，全部引擎（含 ZPTE 四形态）对同一场景必须产出逐字节一致的内容（每场景打印
md5）。只校验自己输出的基准不叫基准。

## 结果

最新：[results/2026-12-06-macos-php8.6.md](results/2026-12-06-macos-php8.6.md)
（macOS Apple Silicon、PHP 8.6.0 CLI + OPcache、2026-12-06）

摘要（200KB × 9 轮中位数，单位 ms；opcache 开启 = 生产常态）。ZPTE 以
四产物语法形态参测（heredoc=默认/BC、nowdoc、quote、native），四形态
渲染输出逐字节一致：

| 场景（opcache 开启） | ZPTE heredoc | ZPTE nowdoc | ZPTE quote | ZPTE native | Twig | Smarty | Blade |
|---|---|---|---|---|---|---|---|
| text-page（渲染） | **0.07** | **0.07** | **0.07** | **0.08** | 0.21 | 0.25 | 0.82 |
| text-page（编译） | **4.10** | 4.10 | 4.92 | 5.68 | 12.75 | 12.86 | 5.55 |
| data-table（渲染） | **0.10** | **0.10** | **0.10** | **0.10** | 0.33 | 0.21 | 0.21 |
| data-table（编译） | **0.17** | 0.15 | 0.15 | 0.15 | 0.81 | 0.79 | 0.28 |
| deep-nest（渲染） | 0.15 | 0.15 | 0.15 | **0.14** | 0.83 | 0.69 | 0.23 |
| deep-nest（编译） | **0.14** | 0.14 | 0.12 | 0.14 | 0.75 | 1.26 | 0.30 |

**opcache 开启（生产常态）时，ZPTE 编译与渲染全部场景第一**——
text-page 渲染 0.07-0.08ms，约为 Twig（0.21ms）的 1/2.4。

**更正**：本基准此前版本显示 ZPTE text-page **落败**（0.38ms）——那是
`opcache.file_update_protection`（2 秒）造成的测量假象：保护窗内新写的
产物每次渲染被重新编译；生产产物早已出窗被缓存，真实渲染 ~0.07ms。
环境矩阵（CLI/FPM × opcache 开关）已将此显式记录（docs/lessons.md
第 5 课）。

解读（详见 docs/methodology.md）：

- **编译：全场景 × 全环境最快**——单遍流式 codegen（不构建 AST），
  口径为 codegen + 产物落盘，约为 Twig/Smarty 的 1/2 至 1/4；
- **渲染（opcache 开启）：ZPTE 三场景全制霸**——text-page 0.07-0.08ms
  （约 2.4 倍于 Twig），数据表格与深嵌套同样领先；产物 echo 执行
  （隔离实测 0.07ms）本就快于 Twig 的 yield+拼接路径；
- **渲染（opcache 关闭）：ZPTE 每渲染重编译（0.34-0.84ms）落后于
  Twig**——但 opcache-off 对 include 型引擎非生产常态，差异如实列出；
- **Blade 多数场景渲染最慢**——每渲染编译文件 stat + include 开销。

我们刻意发布了竞品胜出的场景。作者引擎全赢的基准看起来像被操纵的；
分场景结果 + 解释才是可信形态。

## 复现

```bash
composer install
php -d opcache.enable=1 -d opcache.enable_cli=1 bin/bench.php 200 5
```

- 参数 1：模板大小 KB（默认 200）
- 参数 2：每口径轮数（默认 5，报告中位数）
- `--engine=Twig` 单独测一个引擎（自动子进程隔离）
- `--format=markdown` 输出可直接粘贴的表格

每个引擎在独立子进程中运行（内存峰值测量需要）。输出正确性强制校验：
同场景所有引擎必须产出一致内容。

## 添加引擎

实现 `PhpTemplateBench\EngineAdapter`（name/version/available/init/
prepare/compile/render/persistArtifact/clearCompiledArtifacts/
setAutoEscape），在 `bin/bench.php` 注册，运行。隔离、预热、中位数、
输出校验由运行器统一处理。

## 口径契约（简版）

完整论证：[docs/methodology.md](docs/methodology.md)——我们在自己的
数字上抓到并修正的测量陷阱：[docs/lessons.md](docs/lessons.md)

1. **编译** = 冷缓存、纯编译（结构校验 + codegen），计时。salt 注入
   模板源防止轮间残留产物假命中。ZPTE 此口径不含其生产入口的
   `php -l` lint 子进程（~40ms）——那是正确性特性，不属于"编译"；
2. **渲染** = 稳态：编译产物预热（产物路径跨轮稳定——**渲染口径
   不要注入 salt**：内容哈希产物名逐轮变化会击穿 opcode 缓存，
   曾把本基准早期草稿的渲染测成 1.74ms）、opcache 开启、计时。
   含各引擎真实生产开销（Twig：每渲染 new Environment；
   Blade：每渲染 stat 编译文件；ZPTE：路径守护链）；
3. **内存** = 编译期 peak-delta（已注记的方法学伪影：进程峰值水位
   只增不减——该列显示编译是否抬高峰值，非绝对内存用量）；
4. 中位数（非均值），预热轮排除，子进程隔离。

## 局限

- 单机单环境（macOS / PHP 8.6 / OPcache 开）——数字不可外推到其他栈；
- 模板为合成形态（if/foreach/输出/静态文本 + 过滤器 + 嵌套）——
  继承/组件/i18n 场景在路线图中；
- 渲染口径含各引擎真实每渲染框架开销（上文已注记）——刻意为之。

## License

MIT — 见 [LICENSE](LICENSE)。
