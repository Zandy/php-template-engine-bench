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
