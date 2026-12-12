# 方法论

每个测量列的口径契约与依据。
English: [methodology.md](methodology.md)

## 编译（Compile）

计时的冷缓存编译——结构校验 + 代码生成 **+ 产物落盘**（跨引擎
对齐：Twig `load()` / Blade `compile()` 按设计落盘，故 ZPTE 口径同样
计入产物写入——方法论审计修正；此前 ZPTE 只测内存 `parse()`，低估了
自身编译成本）。salt 注入模板源防止轮间与残留产物假命中（否则 PHP 的
文件 stat 缓存与秒级 mtime 比对会在运行器清空编译目录后产生假命中）。
无 lint 子进程、无渲染。

- ZPTE：`parse()` + 产物写入——结构校验与 codegen 单遍流式融合
  （v1.17.0 融合）；
- Twig：`Environment::load()`（ArrayLoader + 磁盘缓存）；
- Smarty：新模板名 `fetch()`——Smarty 5 编译 API 私有化（编译与渲染
  在 fetch 内交织），口径含一次渲染（约占其编译总量 2%，不对称方向
  为不利 Smarty，披露而非隐瞒）；
- Blade：`BladeCompiler::compile()`。

## 渲染（Render）

计时的稳态渲染——产物**只落盘一次**，随后渲染 N 轮（报中位数）。
含各引擎真实的每渲染生产开销：
- ZPTE：路径守护链（目录解析、新鲜度校验、符号链接/TOCTOU 防线）
  ——刻意为之的安全特性；
- Twig：`Environment::render()`（Twig-reused 对照行证明框架构建成本
  可忽略，0.003ms）；
- Blade：`CompilerEngine` 每渲染 stat 编译文件；
- Smarty：`compile_check=false` 的 `fetch()`。

渲染口径不在轮间重写产物——旧版每轮重写（mtime 变化使 opcache 验证
失效）让 include 型引擎每次"渲染"都在重编译。编译口径保留逐轮 salt
（防编译假命中）；渲染口径保持产物稳定。

### CPU 时间（能效代理）

每渲染 CPU（用户态 + 内核态）按轮经 getrusage 增量采样，取**中位数**
报告——与渲染列同估计量。（旧版实现为「全窗总 CPU÷N」的均值口径，
与渲染中位数混比：右偏分布 + 系统负载下均值被尾部轮次抬高，曾在
1000KB 口径制造「CPU > wall」的倒挂假象——经逐轮剖析探针定位根因。
该修复之前运行的 CPU 数字为均值口径，与渲染列不可直接比较。）真实
能耗（RAPL）本硬件不可测，CPU 时间为登记的代理维度。

## 竞对公平性（配置审计）

竞对一律运行其**文档化的生产最快配置**——不发明让对手变慢的"默认"：

- Twig：`auto_reload` 保持默认（debug 关时即 `false`——Twig 文档化的
  生产配置，即每渲染零新鲜度检查）+ 磁盘类缓存。恒报两变体：`Twig`
  （每渲染新 Environment，朴素用法）与 `Twig-reused`（持久
  Environment，真实应用形态——Twig 最快形态）。「相对 Twig」列应按
  **两变体中更快者**解读（100KB 口径更快的是 Twig-reused；1000KB
  口径是朴素 Twig）。
- Smarty：`compile_check=false`（生产模式）、`caching=false`——页面
  缓存是**能力**维度（与 ZPTE 片段缓存的对比放在 fragment-page），
  吞吐对比必须每渲染真渲染；`escape_html=true` 与 Twig/ZPTE 转义
  口径对齐。Smarty 5 编译 API 私有化，编译口径 = 编译 + 首渲染合并
  （适配器头注释已登记）。
- Blade：裸 `illuminate/view`——最小 Laravel 级栈（真实 Laravel 还要
  再叠层，只会更慢）；`{{ }}` 强制转义无开关（如实标注）；编译视图
  落盘缓存，走其默认 `isExpired` mtime 检查。

偏置方向注记：新鲜度轴上对比**对 ZPTE 保守**——Twig/Smarty 最快形态
完全跳过新鲜度检查，ZPTE 默认 `strict` 每渲染多做一次廉价元数据快
路径检查（`·aged` 行为不含该成本的生产稳态）。ZPTE 自身跑默认配置
（quote 形态、`strict` 新鲜度）——opt-in 的 `tpl_freshness_mode=fast`
从不进 headline 数字。

## 并发（bin/concurrency.php）

每引擎每轮 N 个 worker 进程——真 fan-out：每 worker 独立进程、独立
适配器与编译产物，模拟 FPM worker 池。聚合语义：

- **计时窗**：取最慢 worker 的全生命周期（保守口径）；各 worker
  渲染数求和 → 吞吐。
- **分位数**：各 worker 的 P50/P95/P99 等权均值（近似池化——与
  跨轮池化同一近似级）。
- **轮次**：交错执行——每轮将所选引擎各跑一遍，报跨轮中位数。
- **有效性保障**：worker 进程内强制断言 opcache-on（无 opcache
  拒绝出数）；跨引擎输出等价断言 = 去空白首渲染 md5——精确复用本
  文档比对口径（长度仅作展示）。
- **维度**：`--kb` 缩放 text-page/real-page；`--scenario` 切换场景。
  尺寸与场景纳入环境指纹——跨尺寸/场景结果**不可比**。
- **合理性锚点**：空闲机器上 N worker 应把吞吐推高约 N×；做不到
  则 fan-out 是虚构的（该事故真实发生过，见 docs/lessons.md
  第 8 课）。
- **负载敏感性（2026-12-11/12 实测）**：短渲染在桌面负载下脆弱，
  长渲染稳健。桌面活跃使用时（Chrome/远程桌面，负载 5-13），100KB
  并发（P50 ~70-100µs）大幅波动——ZPTE 各轮 67-78K 渲染/s，单轮
  崩到 40K；而 1000KB（P50 ~500-700µs）在负载 2-13 间保持
  8.7-9.4K（百分之几内）。实操规则：短渲染并发数字要求空闲机器；
  P50 ≥500µs 的工作负载可容忍桌面负载；若某轮 **min 远低于中位**
  （如 44K vs 67K），该轮视为被污染，不报其中位数。

## 环境矩阵（Environment Matrix）

每个场景在**六套环境**中各实测一遍（绝不跨环境推算）：
CLI/FPM × opcache 关 / 开-prot0 / 开-prot2。成因：
`opcache.file_update_protection`（默认 2s）不缓存窗内新写文件——
「编译产物 + 立即渲染」的基准形态落在窗内，include 型引擎每次渲染
都重编译产物；生产编译一次渲染数小时（产物早出窗被缓存）。prot0
模拟出窗稳态、prot2 保留窗内真实；Twig 因类驻留内存免疫。全部
opcache 参数由运行器显式固定，不依赖宿主 php.ini。FPM 经 Apache
mod_proxy_fcgi → php-fpm（自动探测，缺失时跳过 FPM 环境并提示）。

## 内存（Memory）

计时编译前后的 `memory_get_peak_usage(true)` 差值。已注记
的伪影：进程峰值水位只增不减——该列显示的是编译是否抬高了进程峰值，
而非绝对内存用量。因此各引擎在隔离子进程中运行。

## 校验（Validation）

每个场景由所有引擎渲染；去除无意义空白后，所有输出必须
逐字节一致（每场景打印 md5）。指令间空白的摆放/吞留是各引擎的
已定义行为（Twig 会吞部分换行；Blade 的指令解析需要连续同名指令间
有换行；ZPTE 全部输出）——因此"空白归一化后一致"是跨引擎可用的
最强一致性保证。

## 版本（Versions）

每次发布结果都注明竞品确切版本，并用 `composer outdated`
核对是否为最新。绝不对着旧版本竞品跑分——过时对比与作弊不可区分。
