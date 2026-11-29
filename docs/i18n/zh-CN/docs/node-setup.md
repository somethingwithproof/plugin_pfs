<!-- Source: docs/node-setup.md; SHA256: f8d1485fe7a4b0da0488d5997ba0547d95fa75f89a987ea47437a481ee3342d9 -->

<a id="node-setup"></a>
# 节点设置

本页说明如何准备存储节点，让插件的读取器可以读取（[ADR 0009](../../../decisions/0009-read-nodes-through-a-forced-ssh-command.md)）。每个后端都配套 `node/` 下各自固定的无参数强制命令包装脚本，并拒绝其他后端的边界标记输出。这里的内容尚未在真实存储集群上运行；实测见 [#20](https://github.com/somethingwithproof/plugin_pfs/issues/20)、[#27](https://github.com/somethingwithproof/plugin_pfs/issues/27)、[#28](https://github.com/somethingwithproof/plugin_pfs/issues/28) 和[试点计划](../../../pilot-plan.md)。在 Cacti 中安装插件见 [operator-guide.md](operator-guide.md)。

| 后端 | 节点包装脚本 | 所需边界标记 |
|---|---|---|
| `lustre` | [node/pfs-read.sh](../../../../node/pfs-read.sh) | `#pfs-read 1` ... `#pfs-read end` |
| `gpfs` | [node/pfs-read-gpfs.sh](../../../../node/pfs-read-gpfs.sh) | `#pfs-gpfs 1` ... `#pfs-gpfs end` |
| `beegfs` | [node/pfs-read-beegfs.sh](../../../../node/pfs-read-beegfs.sh) | `#pfs-beegfs 1` ... `#pfs-beegfs end` |

<a id="on-each-lustre-server"></a>
## 在每台 Lustre 服务器上

1. 为读取器创建专用的非特权账户，例如 `pfsread`，不设密码且不作其他用途。
2. 将 [node/pfs-read.sh](../../../../node/pfs-read.sh) 安装为 `/usr/local/libexec/pfs-read.sh`，所有者为 root，权限为 0755。它不接受参数，只读取允许列表，并输出带边界标记的内容。
3. 将读取器公钥加入该账户的 `authorized_keys`，将脚本设为强制命令，不允许其他功能：

   ```
   restrict,command="/usr/local/libexec/pfs-read.sh" ssh-ed25519 AAAA... cacti-pfs
   ```

   `restrict` 关闭转发、代理转发、X11 和伪终端。sshd 用强制命令替换客户端要求的任何命令，因此客户端不能运行其他内容。
4. Lustre 2.17 的 OST `stats` 和 `recovery_status` 文件位于 debugfs，默认仅 root 可读。如果不是 root，也没有使账户可读的 debugfs 挂载权限，这些目标会报告容量和状态，但计数器仍未知。允许哪种方式由站点决定（[节点权限](../../../research/node-privileges.md)）。

<a id="what-the-reader-account-needs-by-node-type"></a>
## 各节点类型所需的读取器账户权限

读取器账户仅需读取下表文件，无其他权限：无需 sudo 规则，无需自身组以外的组成员资格，不得在 Lustre 任何位置写入，除强制命令外不得使用登录 shell。此结论源于 Lustre 源码（[节点权限](../../../research/node-privileges.md)），尚未在真实节点确认。

| 节点类型 | 脚本读取的文件 | 非特权账户是否可读 |
|---|---|---|
| OSS（2.15、2.16） | `/sys/fs/lustre` 下的 `osd-*/<fs>-OST*/kbytes*`、`files*` 及 `obdfilter/<fs>-OST*/degraded`、`no_precreate`、`no_create`、`readonly`；`/proc/fs/lustre` 下的 `obdfilter/<fs>-OST*/stats` 和 `recovery_status` | 是 |
| OSS（2.17） | 相同 sysfs 文件；`/sys/kernel/debug/lustre` 下的 `stats` 和 `recovery_status` | sysfs 可以；debugfs 默认仅 root |
| MDS（三个版本） | `/sys/fs/lustre` 下的 `osd-*/<fs>-MDT*/kbytes*`、`files*`；`/proc/fs/lustre` 下的 `mdt/<fs>-MDT*/md_stats` | 是 |
| 任意 | `/sys/fs/lustre` 下的 `version` | 是 |

如果站点授予 2.17 OSS 的 debugfs 访问权限，优先采用通过 `gid` 和 `mode` 允许专用组读取的 debugfs 挂载，而非以 root 运行脚本；注意这会向该组开放整个 debugfs。

<a id="confirm-nothing-more-is-granted"></a>
## 确认未授予额外权限

在每台服务器上，以 root 执行：

```sh
id pfsread                                   # only its own group, plus any debugfs group you chose
sudo -l -U pfsread                           # "not allowed to run sudo"
grep -n pfsread /etc/sudoers /etc/sudoers.d/* 2>/dev/null   # nothing
cat ~pfsread/.ssh/authorized_keys            # exactly one line, starting with restrict,command="/usr/local/libexec/pfs-read.sh"
ls -l /usr/local/libexec/pfs-read.sh         # root-owned, 0755, not writable by pfsread
sshd -T -C user=pfsread,host=cacti,addr=<poller address> | grep -Ei 'permituserenvironment|authorizedkeyscommand|forcecommand'
```

从轮询器以轮询器用户身份，使用配置的密钥和节点 SSH 端口执行（将 `<port>` 替换为该端口）：

```sh
ssh -F /dev/null -p <port> -i /etc/cacti/pfs/id_ed25519 -o UserKnownHostsFile=/etc/cacti/pfs/known_hosts -o HostKeyAlias=<endpoint> pfsread@<address> 'id; cat /etc/shadow'
```

响应必须仅为读取脚本带边界标记的输出（`#pfs-read 1` … `#pfs-read end`），不能含所请求命令的任何输出。其他内容表示强制命令未生效；在将节点添加到注册表前修复。检查 `PermitUserEnvironment` 为 `no`，并且没有 `Match` 块或 `AuthorizedKeysCommand` 给账户其他密钥或命令。

<a id="on-each-ibm-storage-scale-gpfs-node"></a>
## 在每台 IBM Storage Scale (GPFS) 节点上

1. 为读取器创建专用账户，例如 `pfsread`。
2. 将 [node/pfs-read-gpfs.sh](../../../../node/pfs-read-gpfs.sh) 安装为 `/usr/local/libexec/pfs-read-gpfs.sh`，所有者为 root，权限为 0755。它不接受参数，忽略 `SSH_ORIGINAL_COMMAND`，仅运行只读 `mmpmon -p -s`（仅 `fs_io_s` 和 `io_s`，绝不执行 `reset` 或 `vio_s_reset`）、可选的 `mmdf <fs> -Y` 和 `mmdiag --version`，并限制分段和总输出大小。
3. 在 `~pfsread/.ssh/authorized_keys` 中配置强制命令：

   ```
   restrict,command="/usr/local/libexec/pfs-read-gpfs.sh" ssh-ed25519 AAAA... cacti-pfs
   ```

4. **单节点 `mmdf` 规则：** 遵循 IBM 建议（[mmpmon 调研](../../../research/mmpmon.md)），每个文件系统仅在一个指定的采集节点上启用 `COLLECT_MMDF=1`，其他节点设为 `COLLECT_MMDF=0`，以确保 `mmdf` 容量目标（`<fs>-OST<nnnn>`、`<fs>-MDT<nnnn>`）拥有单一权威来源，同时各节点仍独立上报每节点 `mmpmon` 计数器。
5. **权限边界：** `mmpmon` 在 GPFS 节点上需要 root 权限；Cacti 轮询器绝不持有 root 凭据。请通过受限的 root 所有 sudoers 规则或本地采集服务在节点本地封装 `mmpmon`。
6. **边界标记契约（`lib/GpfsBackend.php`）：** 输出必须以 `#pfs-gpfs 1` 开头并以 `#pfs-gpfs end` 结尾。支持的分段为 `== version`、`== mmpmon_fs_io_s`、`== mmpmon_io_s`、`== mmdf`、`== waiters`、`== nsd_stats` 和 `== rpc_latency`。

<a id="on-each-beegfs-management-or-server-node"></a>
## 在每台 BeeGFS 管理或服务器节点上

1. 为读取器创建专用的非特权账户，例如 `pfsread`。
2. 将 [node/pfs-read-beegfs.sh](../../../../node/pfs-read-beegfs.sh) 安装为 `/usr/local/libexec/pfs-read-beegfs.sh`，所有者为 root，权限为 0755，并在该 root 所有的脚本中将 `BEEGFS_FS_NAME` 设为已注册的文件系统名称（1–8 个字符，匹配 `[A-Za-z0-9_-]`）。
3. 在 `~pfsread/.ssh/authorized_keys` 中配置强制命令：

   ```
   restrict,command="/usr/local/libexec/pfs-read-beegfs.sh" ssh-ed25519 AAAA... cacti-pfs
   ```

4. **读取路径选项：** 包装脚本调用只读 `beegfs target list`（BeeGFS 8.x）或 `beegfs-ctl --listtargets --spaceinfo --state`（BeeGFS 7.4）。运行 `beegfs-mon` 的站点也可由本地 root 所有的导出器写入预封装的 `#pfs-beegfs 1` ... `#pfs-beegfs end` 文件，并将 `SNAPSHOT_FILE` 指向该普通文件（拒绝符号链接）。
5. **边界标记契约（`lib/BeegfsBackend.php`）：** 输出必须以 `#pfs-beegfs 1` 开头并以 `#pfs-beegfs end` 结尾。支持的分段为 `== version`、`== storage_targets`、`== meta_targets` 和 `== rpc_latency`。目标行使用 `target fs=<name> id=<int> reachability=online|probably-offline|offline consistency=GOOD|NEEDS_RESYNC|BAD disk_space_total=<bytes> disk_space_free=<bytes> inodes_total=<n> inodes_free=<n>` 及可选的每间隔仪表字段。

<a id="on-each-cacti-poller-that-reads-nodes"></a>
## 在每个读取节点的 Cacti 轮询器上

1. 将私钥放在 **SSH 密钥文件** 指定路径（默认 `/etc/cacti/pfs/id_ed25519`），仅轮询器用户可读。插件绝不创建、复制或打印它。其他用户可读时，健康页面会警告。
2. 将每个节点主机密钥放在 **已知主机文件**（默认 `/etc/cacti/pfs/known_hosts`），按注册时完全相同的端点名称记录。读取器连接解析后的地址，并将 `HostKeyAlias` 设为端点；拒绝缺失或变更的密钥。它绝不自行接受新密钥。
3. 在注册表页面允许该轮询器可访问的网络。节点端点只要解析到任何范围外地址，就既不保存也不读取。

<a id="ssh-options"></a>
## SSH 选项

读取器运行 `ssh` 时，将 `-F /dev/null` 放在其他所有选项之前，因此不会读取轮询器用户的 `~/.ssh/config` 或系统 `ssh_config`，其中内容无法添加或更改选项。通过插件设置（设置、并行文件系统）配置站点值：SSH 客户端路径、密钥文件、已知主机文件、连接超时、读取超时、最大响应大小、读取器预算和并发数。节点端口及登录名在注册表中逐节点设置。不支持这些设置之外的选项，例如跳板主机或代理命令。
