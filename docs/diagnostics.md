# 环境诊断

`tools/diagnose.php` 用于排查“为什么没有捕获”。兼容 PHP 7.4 / 8.x，不运行目标业务脚本，不重置 OPcache，不修改 INI、捕获索引或已保存的源码。

## 运行方式

扩展已经在 CLI 的 INI 中配置时，从仓库根目录运行：

```bash
php tools/diagnose.php
php tools/diagnose.php --source /www/shop/index.php
```

使用与实际捕获相同的 PHP 二进制、`-c` 和 `-d` 参数。例如临时加载构建产物：

```bash
php -d "extension=$PWD/modules/decrypt.so" \
    -d decrypt.switch=enable \
    -d decrypt.project_root=/www/shop \
    -d decrypt.save_path=/data/php-captures/shop \
    -d opcache.enable_cli=0 \
    tools/diagnose.php --source /www/shop/index.php
```

项目和输出目录应提前创建。`--source` 可使用绝对路径或相对当前工作目录的路径，仅检查该文件的路径、过滤规则和磁盘大小，不执行或解密它。使用 beast 时，仍需先加载 `decrypt.so`，再加载 `beast.so`。

诊断脚本建议保存在目标项目之外。如果脚本本身位于启用捕获的项目中，PHP 在运行诊断之前编译它时，扩展仍可能正常捕获诊断脚本；工具不会临时关闭捕获。

### 写入探测

默认只检查路径和可写权限。要确认当前用户实际能完成写入操作，可显式增加：

```bash
php tools/diagnose.php --source /www/shop/index.php --probe-write
```

工具在输出根目录创建随机命名的私有 `.decrypt-diagnose-*` 子目录，检查独占创建、`flock`、完整写入、flush、同目录 rename 和读取比对，结束时清理。不会覆盖已有文件。输出路径包含符号链接、项目边界冲突等错误时不进行探测。

探测只验证此目录和此进程的基本文件操作，不保证磁盘余量、配额、所有现有深层文件权限、网络文件系统语义、`fsync`、并发负载或崩溃恢复。正常异常路径会清理探测文件；进程被强制终止时可能留下临时目录。

### JSON 与退出码

```bash
php -d display_errors=stderr tools/diagnose.php --json > diagnostic.json
```

报告包含 `schema`、`runtime`、`ini`、`open_basedir`、`error_log`、`opcache`、`checks` 和 `summary`。`checks` 的每项具有稳定的 `id`，以及 `status` 和 `message`；`status` 为 `pass`、`warn`、`fail` 或 `info`。报告列出实际加载及扫描的 INI 路径和 decrypt 的 global/local 值，不输出整个 `phpinfo()` 或环境变量。

| 退出码 | 含义 |
|---|---|
| `0` | 未发现阻断项，仍可能存在警告；不代表已经捕获到明文 |
| `1` | 发现阻断项，或无法生成 JSON 报告 |
| `2` | 命令行参数错误或不是 CLI 运行方式 |

`json` 模块未加载时，文本诊断仍可报告缺失依赖，`--json` 则向标准错误输出原因。PHP 自身的启动警告发生在工具运行前，需要结合标准错误和 PHP/FPM 错误日志查看。

## 检查范围

| 检查 | 诊断内容 |
|---|---|
| 运行时与模块 | PHP 版本、二进制、架构、NTS/ZTS、当前有效 UID（有 POSIX 扩展时），以及 hash/json/decrypt 是否加载 |
| 实际配置 | 当前 CLI 加载的主 INI、扫描文件、所有 decrypt 配置的 global/local 值、open_basedir 和 error_log |
| 捕获开关 | `decrypt.switch` 必须精确为 `enable`；提示 eval、历史或索引关闭造成的影响 |
| beast 顺序 | 根据当前模块注册顺序检查 decrypt 是否在 beast 之前；不读取或证明当前 C 编译钩子链 |
| 项目与输出 | 目录存在、绝对路径、物理路径边界、输出是否位于项目内、输出路径已有的符号链接 |
| 输出权限 | 当前用户的写入与目录搜索权限，已存在的 current/locks/objects/eval 和 index.jsonl 的类型、符号链接及权限 |
| 过滤与大小 | 验证排除 JSON 和大小上限；指定 source 时检查实际路径、排除规则、输出子树、镜像路径符号链接及磁盘大小 |
| OPcache | 当前 CLI 的启用配置和可见状态，提醒缓存命中可能绕过文件编译入口；不清理缓存 |

排除和大小校验遵循捕获端规则：路径按完整段匹配，POSIX 文件名中的反斜杠保留为普通字符；大小支持 K/M/G，并按当前 PHP 的整数上限拒绝溢出。加密文件的磁盘大小不一定等于进入捕获钩子的明文大小，因此文件超限提示是警告；eval 体也单独计算。

`open_basedir` 可能让 PHP 脚本无法检查输出目录的部分父路径。这种情况下会提示符号链接检查不完整，不会把未检查到的路径报告为通过。工具不遍历整个项目或历史对象库；完整性检查使用 [verify-captures.php](../tools/verify-captures.php)。

## FPM 排查

本工具检查当前 **CLI 进程**，不能据此断定 FPM worker 的配置、用户、权限或 OPcache 状态相同，也不提供可公开访问的 Web 诊断入口。

排查 FPM 时，先核对该 FPM 的 PHP 版本、主 INI、扫描目录和 pool 配置，包括 `php_admin_value`、运行用户、`chroot` 与 `open_basedir`；扩展及捕获钩子需要在进程启动阶段启用，配置更改后重启或重新加载 FPM。再用相同 PHP 安装和配置、尽量以 worker 用户执行 CLI 诊断作为辅助，并查看真实请求的 FPM 错误日志。

CLI 的 `-d opcache.enable_cli=0` 不会关闭 FPM 的 OPcache。FPM 捕获验证需要针对该 FPM 设置 `opcache.enable=0` 并重新加载；工具不会自动改配置或清缓存。

诊断通过后仍无输出时，应确认请求确实执行了目标文件、文件物理路径位于项目范围内、加载顺序适用于当前加密扩展，以及代码进入了编译钩子。可设置 `decrypt.log_skips=1` 查看排除/大小跳过原因。源码是否为明文最终仍取决于上游加密扩展的实现和实际钩子链。
