<!-- Source: docs/node-setup.md; SHA256: f8d1485fe7a4b0da0488d5997ba0547d95fa75f89a987ea47437a481ee3342d9 -->

<a id="node-setup"></a>
# إعداد العقد

كيفية إعداد عقدة تخزين كي يستطيع قارئ الملحق قراءتها ([ADR 0009](../../../decisions/0009-read-nodes-through-a-forced-ssh-command.md)). يقترن كل محرك خلفي بسكربت غلاف أمر مفروض ثابت بلا معاملات ضمن `node/` ويرفض أي خرج مؤطّر لمحرك خلفي آخر. لم يُنفذ شيء هنا على عنقود تخزين حقيقي بعد؛ الفحوص الحية في [#20](https://github.com/somethingwithproof/plugin_pfs/issues/20) و[#27](https://github.com/somethingwithproof/plugin_pfs/issues/27) و[#28](https://github.com/somethingwithproof/plugin_pfs/issues/28) و[خطة التجربة](../../../pilot-plan.md). تثبيت الملحق في Cacti موثّق في [operator-guide.md](operator-guide.md).

| المحرك الخلفي | سكربت غلاف العقدة | التأطير المطلوب |
|---|---|---|
| `lustre` | [node/pfs-read.sh](../../../../node/pfs-read.sh) | `#pfs-read 1` ... `#pfs-read end` |
| `gpfs` | [node/pfs-read-gpfs.sh](../../../../node/pfs-read-gpfs.sh) | `#pfs-gpfs 1` ... `#pfs-gpfs end` |
| `beegfs` | [node/pfs-read-beegfs.sh](../../../../node/pfs-read-beegfs.sh) | `#pfs-beegfs 1` ... `#pfs-beegfs end` |

<a id="on-each-lustre-server"></a>
## على كل خادم Lustre

1. أنشئ حسابًا مخصصًا غير ذي امتيازات للقارئ، مثل `pfsread`، دون كلمة مرور أو استخدام آخر.
2. ثبّت [node/pfs-read.sh](../../../../node/pfs-read.sh) في `/usr/local/libexec/pfs-read.sh` بملكية root ووضع 0755. لا يقبل معاملات، ولا يقرأ إلا قائمة السماح، ويطبع خرجًا ذا علامات حدود.
3. أضف مفتاح القارئ العام إلى `authorized_keys` للحساب مع السكربت كأمر مفروض، ودون السماح بشيء آخر:

   ```
   restrict,command="/usr/local/libexec/pfs-read.sh" ssh-ed25519 AAAA... cacti-pfs
   ```

   يعطّل `restrict` إعادة التوجيه وإعادة توجيه الوكيل وX11 والطرفية الوهمية. يشغّل sshd الأمر المفروض بدل أي طلب للعميل، فلا يستطيع العميل تشغيل شيء آخر.
4. على Lustre 2.17، ملفا OST `stats` و`recovery_status` في debugfs، ولا يقرأهما افتراضيًا إلا root. دون root أو تركيب debugfs بوضع يسمح للحساب بقراءتهما، تبلّغ تلك الأهداف السعة والحالة لكن تبقى عداداتها مجهولة. ما يُسمح به قرار للموقع ([امتيازات العقد](../../../research/node-privileges.md)).

<a id="what-the-reader-account-needs-by-node-type"></a>
## احتياجات حساب القارئ حسب نوع العقدة

يحتاج الحساب قراءة الملفات أدناه فقط: دون قاعدة sudo، أو عضوية مجموعة سوى مجموعته، أو كتابة في أي موضع من Lustre، أو استخدام صدفة تسجيل الدخول إلا للأمر المفروض. مستمد من مصدر Lustre ([امتيازات العقد](../../../research/node-privileges.md))؛ ولم يُؤكد على عقدة حقيقية بعد.

| نوع العقدة | الملفات التي يقرأها السكربت | مقروءة لحساب غير ذي امتيازات |
|---|---|---|
| OSS (2.15، 2.16) | `osd-*/<fs>-OST*/kbytes*` و`files*` و`obdfilter/<fs>-OST*/degraded` و`no_precreate` و`no_create` و`readonly` تحت `/sys/fs/lustre`؛ و`obdfilter/<fs>-OST*/stats` و`recovery_status` تحت `/proc/fs/lustre` | نعم |
| OSS (2.17) | ملفات sysfs نفسها؛ و`stats` و`recovery_status` تحت `/sys/kernel/debug/lustre` | sysfs نعم؛ debugfs لـroot فقط افتراضيًا |
| MDS (الإصدارات الثلاثة) | `osd-*/<fs>-MDT*/kbytes*` و`files*` تحت `/sys/fs/lustre`؛ و`mdt/<fs>-MDT*/md_stats` تحت `/proc/fs/lustre` | نعم |
| أي نوع | `version` تحت `/sys/fs/lustre` | نعم |

إذا منح الموقع وصول debugfs على OSS 2.17، ففضّل تركيبًا تسمح فيه `gid` و`mode` بالقراءة لمجموعة مخصصة بدل تشغيل السكربت كـroot، وانتبه أن ذلك يفتح debugfs كله لتلك المجموعة.

<a id="confirm-nothing-more-is-granted"></a>
## التأكد من عدم منح صلاحيات إضافية

على كل خادم، بصفتك root:

```sh
id pfsread                                   # only its own group, plus any debugfs group you chose
sudo -l -U pfsread                           # "not allowed to run sudo"
grep -n pfsread /etc/sudoers /etc/sudoers.d/* 2>/dev/null   # nothing
cat ~pfsread/.ssh/authorized_keys            # exactly one line, starting with restrict,command="/usr/local/libexec/pfs-read.sh"
ls -l /usr/local/libexec/pfs-read.sh         # root-owned, 0755, not writable by pfsread
sshd -T -C user=pfsread,host=cacti,addr=<poller address> | grep -Ei 'permituserenvironment|authorizedkeyscommand|forcecommand'
```

من المستطلع، بصفتك مستخدمه، وبالمفتاح ومنفذ SSH للعقدة المضبوطين (استبدل `<port>` بذلك المنفذ):

```sh
ssh -F /dev/null -p <port> -i /etc/cacti/pfs/id_ed25519 -o UserKnownHostsFile=/etc/cacti/pfs/known_hosts -o HostKeyAlias=<endpoint> pfsread@<address> 'id; cat /etc/shadow'
```

يجب ألا تكون الإجابة إلا خرج سكربت القراءة ذي العلامات (`#pfs-read 1` … `#pfs-read end`)، دون أي خرج للأمر المطلوب. أي شيء آخر يعني أن الأمر المفروض غير فعال؛ أصلحه قبل إضافة العقدة إلى السجل. تحقق من أن `PermitUserEnvironment` يساوي `no` وأن لا كتلة `Match` ولا `AuthorizedKeysCommand` تمنح الحساب مفتاحًا أو أمرًا آخر.

<a id="on-each-ibm-storage-scale-gpfs-node"></a>
## على كل عقدة IBM Storage Scale (GPFS)

1. أنشئ حسابًا مخصصًا للقارئ، مثل `pfsread`.
2. ثبّت [node/pfs-read-gpfs.sh](../../../../node/pfs-read-gpfs.sh) في `/usr/local/libexec/pfs-read-gpfs.sh` بملكية root ووضع 0755. لا يقبل معاملات، ويتجاهل `SSH_ORIGINAL_COMMAND`، ولا يشغّل إلا أوامر للقراءة فقط: `mmpmon -p -s` (`fs_io_s` و`io_s` فقط، دون `reset` أو `vio_s_reset` مطلقًا)، و`mmdf <fs> -Y` الاختياري، و`mmdiag --version`، مع تقييد حجم الأقسام والحجم الإجمالي للخرج.
3. اضبط الأمر المفروض في `~pfsread/.ssh/authorized_keys`:

   ```
   restrict,command="/usr/local/libexec/pfs-read-gpfs.sh" ssh-ed25519 AAAA... cacti-pfs
   ```

4. **قاعدة `mmdf` على عقدة واحدة:** وفق إرشادات IBM ([بحث mmpmon](../../../research/mmpmon.md))، فعّل `COLLECT_MMDF=1` على عقدة جمع واحدة مخصصة لكل نظام ملفات واضبط `COLLECT_MMDF=0` على سائر العقد كي تملك أهداف السعة `mmdf` (`<fs>-OST<nnnn>` و`<fs>-MDT<nnnn>`) مصدرًا موثوقًا واحدًا بينما تواصل كل عقدة الإبلاغ عن عدادات `mmpmon` المستقلة الخاصة بها.
5. **حدود الصلاحيات:** يتطلب `mmpmon` صلاحية root على عقدة GPFS؛ ولا يحتفظ مستطلع Cacti ببيانات اعتماد root مطلقًا. غلّف `mmpmon` محليًا عبر قاعدة sudoers مقيدة مملوكة لـroot أو خدمة جمع محلية تغذي الأمر المفروض.
6. **عقد التأطير (`lib/GpfsBackend.php`):** يجب أن يبدأ الخرج بـ`#pfs-gpfs 1` وينتهي بـ`#pfs-gpfs end`. الأقسام المدعومة هي `== version` و`== mmpmon_fs_io_s` و`== mmpmon_io_s` و`== mmdf` و`== waiters` و`== nsd_stats` و`== rpc_latency`.

<a id="on-each-beegfs-management-or-server-node"></a>
## على كل عقدة إدارة أو خادم BeeGFS

1. أنشئ حسابًا مخصصًا غير ذي امتيازات للقارئ، مثل `pfsread`.
2. ثبّت [node/pfs-read-beegfs.sh](../../../../node/pfs-read-beegfs.sh) في `/usr/local/libexec/pfs-read-beegfs.sh` بملكية root ووضع 0755، واضبط `BEEGFS_FS_NAME` داخل السكربت المملوك لـroot على اسم نظام الملفات المسجّل (1–8 أحرف مطابقة لـ`[A-Za-z0-9_-]`).
3. اضبط الأمر المفروض في `~pfsread/.ssh/authorized_keys`:

   ```
   restrict,command="/usr/local/libexec/pfs-read-beegfs.sh" ssh-ed25519 AAAA... cacti-pfs
   ```

4. **خيارات مسار القراءة:** يستعلم الغلاف بوضع القراءة فقط عبر `beegfs target list` (BeeGFS 8.x) أو `beegfs-ctl --listtargets --spaceinfo --state` (BeeGFS 7.4). ويمكن للمواقع التي تشغّل `beegfs-mon` استخدام مصدّر محلي مملوك لـroot لكتابة ملف مؤطّر مسبقًا `#pfs-beegfs 1` ... `#pfs-beegfs end` وتوجيه `SNAPSHOT_FILE` إلى ذلك الملف العادي (تُرفض الروابط الرمزية).
5. **عقد التأطير (`lib/BeegfsBackend.php`):** يجب أن يبدأ الخرج بـ`#pfs-beegfs 1` وينتهي بـ`#pfs-beegfs end`. الأقسام المدعومة هي `== version` و`== storage_targets` و`== meta_targets` و`== rpc_latency`. تستخدم أسطر الأهداف `target fs=<name> id=<int> reachability=online|probably-offline|offline consistency=GOOD|NEEDS_RESYNC|BAD disk_space_total=<bytes> disk_space_free=<bytes> inodes_total=<n> inodes_free=<n>` مع حقول قياس اختيارية لكل فترة.

<a id="on-each-cacti-poller-that-reads-nodes"></a>
## على كل مستطلع Cacti يقرأ العقد

1. ضع المفتاح الخاص في مسار **ملف مفتاح SSH** (افتراضيًا `/etc/cacti/pfs/id_ed25519`)، مقروءًا لمستخدم المستطلع فقط. لا ينشئه الملحق ولا ينسخه ولا يطبعه مطلقًا. تحذر صفحة الصحة إذا أمكن لمستخدمين آخرين قراءته.
2. ضع مفتاح مضيف كل عقدة في **ملف المضيفين المعروفين** (افتراضيًا `/etc/cacti/pfs/known_hosts`)، تحت اسم نقطة النهاية المسجّل حرفيًا. يتصل القارئ بالعنوان المحلول مع ضبط `HostKeyAlias` إلى نقطة النهاية، ويرفض المفتاح المفقود أو المتغير. لا يقبل مفتاحًا جديدًا بنفسه مطلقًا.
3. اسمح في صفحة السجل بالشبكات التي يجوز لهذا المستطلع الوصول إليها. العقدة التي تُحل نقطة نهايتها إلى أي عنوان خارجها لا تُحفظ ولا تُقرأ.

<a id="ssh-options"></a>
## خيارات SSH

يشغّل القارئ `ssh` مع `-F /dev/null` قبل كل الخيارات الأخرى، فلا يُقرأ `~/.ssh/config` لمستخدم المستطلع ولا `ssh_config` للنظام، ولا يستطيع محتواهما إضافة خيار أو تغييره. اضبط قيم الموقع في إعدادات الملحق (الإعدادات، أنظمة الملفات المتوازية): مسار عميل SSH وملف المفتاح وملف المضيفين المعروفين ومهلة الاتصال ومهلة القراءة وأقصى حجم استجابة وميزانية القارئ والتزامن. يُضبط منفذ العقدة واسم الدخول لكل عقدة في السجل. لا تُدعم الخيارات خارج هذه الإعدادات، مثل مضيف وسيط أو أمر وكيل.
