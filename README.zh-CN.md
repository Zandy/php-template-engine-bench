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
（macOS Apple Silicon、PHP 8.6.0、环境矩阵 CLI/FPM × opcache 关/开-prot0/开-prot2、2026-12-06）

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

### 完整环境矩阵（text-page 渲染，ms）

include 型引擎面对的两种状态——稳态 vs 部署后 2 秒窗口：

| 环境 | ZPTE heredoc | ZPTE nowdoc | ZPTE quote | ZPTE native | Twig | Smarty | Blade |
|---|---|---|---|---|---|---|---|
| cli-opcache-off | 0.87 | 0.66 | 0.46 | 0.40 | 0.20 | 0.29 | 1.46 |
| **cli-on-prot0**（稳态） | **0.07** | **0.07** | **0.08** | **0.07** | 0.24 | 0.31 | 0.84 |
| cli-on-prot2（窗内） | 0.91 | 0.66 | 0.42 | 0.38 | 0.21 | 0.28 | 1.44 |
| fpm-opcache-off | 0.84 | 0.66 | 0.47 | 0.40 | 0.20 | 0.29 | 1.50 |
| **fpm-on-prot0**（稳态） | **0.08** | **0.08** | **0.08** | **0.08** | 0.22 | 0.27 | 0.86 |
| fpm-on-prot2（窗内） | 0.88 | 0.64 | 0.44 | 0.40 | 0.24 | 0.27 | 1.47 |

读法：稳态（`*-on-prot0`，占生产 99.9% 时间）ZPTE 胜约 2.5 倍；
窗内（`*-on-prot2`）或 opcache 关时 include 型引擎每渲染重编译、
落后 Twig（其编译类驻留内存）——短暂部署窗口，非稳态。

data-table / deep-nest 渲染（稳态）：ZPTE 全环境领先——data-table
0.10-0.13ms（Twig 0.31-0.34）、deep-nest 0.14-0.17ms（Twig 0.80-0.83）。
完整分场景 × 分环境数据见
[results/2026-12-06-macos-php8.6.md](results/2026-12-06-macos-php8.6.md)。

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

### Docker（一条命令，零配置）

```bash
git clone <bench-repo> && cd php-template-engine-bench
ZPTE_PATH=/path/to/php-template-engine docker compose run --rm bench
```

镜像内含 PHP CLI + php-fpm + Apache（mod_proxy_fcgi）+ opcache +
composer——完整 6 环境矩阵在单个容器内运行（FPM 环境在容器内
127.0.0.1 自编排，无需额外服务）。`ZPTE_PATH` 指向含四形态支持的
ZPTE 源码（quote/native 为开发分支特性），默认取相邻 worktree。
构建参数：`PHP_VERSION`（默认 8.5）。

**PHP 版本支持（OrbStack 实测，cli-on-prot0 / fpm-on-prot0 全通）**：

| PHP 版本 | 构建 | 运行 | 编译 ms | 渲染 ms |
|---|---|---|---|---|
| 8.6 | ✓ | ✓ CLI+FPM | 3.7-4.8 | 0.09-0.11 |
| 8.5 | ✓ | ✓ CLI+FPM | 3.6-4.8 | 0.09-0.19 |
| 8.4 | ✓ | ✓ CLI | 3.5-4.6 | 0.08-0.11 |
| 8.3 | ✗ | ✗ | composer.lock 内 symfony 8.2 需 ≥8.4.1（锁不兼容） |
| 8.1-8.2 | ✗ | ✗ | 同上（需以 platform php=8.1 重生成锁才可支持） |

### 手动

**前置依赖**：PHP CLI ≥ 8.1（含 opcache 扩展）。FPM 环境另需
`php-fpm` 与带 `mod_proxy_fcgi` 的 Apache `httpd`（自动探测；缺失时
自动跳过 FPM 环境并提示——CLI 环境照常运行）。

```bash
composer install

# 完整环境矩阵（6 环境：CLI/FPM × opcache 关/开-prot0/开-prot2）
php bin/bench-env.php 200 9

# 单环境 / 单引擎 / 经典 CLI
php bin/bench-env.php 200 9 --env=cli-on-prot0
php -d opcache.enable_cli=1 bin/bench.php 200 5 --engine=ZPTE --format=markdown
```

- 参数 1：模板大小 KB（默认 200）；参数 2：轮数（报告中位数）。
- `--env=` 选择环境：`cli-opcache-off`、`cli-on-prot0`、`cli-on-prot2`、
  `fpm-opcache-off`、`fpm-on-prot0`、`fpm-on-prot2`。
- 运行器显式固定全部 opcache 参数（`opcache.enable`、`enable_cli`、
  `file_update_protection`）——结果不依赖你的 php.ini。

**预期结论**（跨机器稳健；绝对数值随硬件变，*相对*结论应可复现）：

1. **出窗稳态（`*-on-prot0`）**：ZPTE 编译与渲染全场景第一，
   text-page 渲染约为 Twig 的 1/2~1/2.5；
2. **部署窗内（`*-on-prot2`）或 opcache 关**：include 型引擎
  （ZPTE/Blade/Smarty）每渲染重编译产物、落后 Twig（其编译类驻留
   内存）——这只是 2 秒部署窗口，非稳态；
3. **编译**：全环境 ZPTE 约为 Twig/Smarty 的 1/2~1/3；
4. 全引擎同场景输出逐字节一致（md5 强制校验）。

若你的复现与上述结论矛盾，那是基准的 bug——请带上 `php -v`、操作系统
与 `bench-env.php` 完整输出开 issue。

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

- 单机（macOS Apple Silicon / PHP 8.6.0）+ 环境矩阵（CLI/FPM × opcache 关/开-prot0/开-prot2）——绝对数值随硬件变，*相对*结论应可复现；
- 模板为合成形态（if/foreach/输出/静态文本 + 过滤器 + 嵌套）——
  继承/组件/i18n 场景在路线图中；
- 渲染口径含各引擎真实每渲染框架开销（上文已注记）——刻意为之。

## License

MIT — 见 [LICENSE](LICENSE)。
