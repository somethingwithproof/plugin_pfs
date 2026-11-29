<!-- Source: docs/node-setup.md; SHA256: f8d1485fe7a4b0da0488d5997ba0547d95fa75f89a987ea47437a481ee3342d9 -->

<a id="node-setup"></a>
# नोड सेटअप

स्टोरेज नोड तैयार करने का तरीका ताकि प्लगइन का रीडर उसे पढ़ सके ([ADR 0009](../../../decisions/0009-read-nodes-through-a-forced-ssh-command.md))। प्रत्येक बैकएंड `node/` के अंतर्गत अपने निश्चित, आर्ग्युमेंट-रहित अनिवार्य-कमांड रैपर के साथ जुड़ता है और किसी अन्य बैकएंड के सीमाचिह्न वाले आउटपुट को अस्वीकार करता है। यहाँ की कोई प्रक्रिया अभी असली स्टोरेज क्लस्टर पर नहीं चली; वास्तविक जाँच [#20](https://github.com/somethingwithproof/plugin_pfs/issues/20), [#27](https://github.com/somethingwithproof/plugin_pfs/issues/27), [#28](https://github.com/somethingwithproof/plugin_pfs/issues/28) और [पायलट योजना](../../../pilot-plan.md) में हैं। Cacti में इंस्टॉल के लिए [operator-guide.md](operator-guide.md) देखें।

| बैकएंड | नोड रैपर स्क्रिप्ट | आवश्यक सीमाचिह्न |
|---|---|---|
| `lustre` | [node/pfs-read.sh](../../../../node/pfs-read.sh) | `#pfs-read 1` ... `#pfs-read end` |
| `gpfs` | [node/pfs-read-gpfs.sh](../../../../node/pfs-read-gpfs.sh) | `#pfs-gpfs 1` ... `#pfs-gpfs end` |
| `beegfs` | [node/pfs-read-beegfs.sh](../../../../node/pfs-read-beegfs.sh) | `#pfs-beegfs 1` ... `#pfs-beegfs end` |

<a id="on-each-lustre-server"></a>
## हर Lustre सर्वर पर

1. रीडर के लिए अलग, बिना विशेषाधिकार वाला खाता बनाएँ, जैसे `pfsread`, बिना पासवर्ड और किसी अन्य उपयोग के।
2. [node/pfs-read.sh](../../../../node/pfs-read.sh) को `/usr/local/libexec/pfs-read.sh` पर root स्वामित्व और 0755 मोड में इंस्टॉल करें। यह आर्ग्युमेंट नहीं लेता, केवल अनुमति सूची पढ़ता और सीमाचिह्न वाला आउटपुट देता है।
3. रीडर की सार्वजनिक कुंजी खाते के `authorized_keys` में जोड़ें, स्क्रिप्ट को अनिवार्य कमांड बनाएँ और कुछ और अनुमति न दें:

   ```
   restrict,command="/usr/local/libexec/pfs-read.sh" ssh-ed25519 AAAA... cacti-pfs
   ```

   `restrict` फ़ॉरवर्डिंग, एजेंट फ़ॉरवर्डिंग, X11 और छद्म टर्मिनल बंद करता है। क्लाइंट जो भी माँगे, sshd उसके स्थान पर अनिवार्य कमांड चलाता है, इसलिए क्लाइंट कुछ और नहीं चला सकता।
4. Lustre 2.17 में OST `stats` और `recovery_status` फ़ाइलें debugfs में हैं, जिन्हें डिफ़ॉल्ट रूप से केवल root पढ़ सकता है। root या खाते को पढ़ने देने वाले debugfs माउंट मोड के बिना वे टारगेट क्षमता और स्थिति देते हैं लेकिन काउंटर अज्ञात रहते हैं। क्या अनुमति देना है, यह साइट का निर्णय है ([नोड विशेषाधिकार](../../../research/node-privileges.md))।

<a id="what-the-reader-account-needs-by-node-type"></a>
## नोड प्रकार के अनुसार रीडर खाते की आवश्यकताएँ

खाते को केवल नीचे की फ़ाइलें पढ़नी हैं: sudo नियम नहीं, अपने समूह के अलावा सदस्यता नहीं, Lustre में कहीं लेखन नहीं और अनिवार्य कमांड के अलावा लॉगिन शेल उपयोग नहीं। Lustre स्रोत से निकाला गया ([नोड विशेषाधिकार](../../../research/node-privileges.md)); असली नोड पर अभी पुष्टि नहीं हुई।

| नोड प्रकार | स्क्रिप्ट की पढ़ी फ़ाइलें | बिना विशेषाधिकार के पठनीय |
|---|---|---|
| OSS (2.15, 2.16) | `/sys/fs/lustre` के अंतर्गत `osd-*/<fs>-OST*/kbytes*`, `files*` और `obdfilter/<fs>-OST*/degraded`, `no_precreate`, `no_create`, `readonly`; `/proc/fs/lustre` में `obdfilter/<fs>-OST*/stats` तथा `recovery_status` | हाँ |
| OSS (2.17) | वही sysfs फ़ाइलें; `/sys/kernel/debug/lustre` में `stats` और `recovery_status` | Sysfs हाँ; debugfs डिफ़ॉल्ट में केवल root |
| MDS (तीनों) | `/sys/fs/lustre` में `osd-*/<fs>-MDT*/kbytes*`, `files*`; `/proc/fs/lustre` में `mdt/<fs>-MDT*/md_stats` | हाँ |
| सभी | `/sys/fs/lustre` में `version` | हाँ |

साइट 2.17 OSS पर debugfs पहुँच दे तो स्क्रिप्ट root से चलाने के बजाय ऐसा debugfs माउंट चुनें जिसके `gid` और `mode` अलग समूह को पढ़ने दें; ध्यान रखें इससे पूरा debugfs उस समूह के लिए खुलता है।

<a id="confirm-nothing-more-is-granted"></a>
## पुष्टि करें कि अतिरिक्त अनुमति नहीं मिली

हर सर्वर पर root के रूप में:

```sh
id pfsread                                   # only its own group, plus any debugfs group you chose
sudo -l -U pfsread                           # "not allowed to run sudo"
grep -n pfsread /etc/sudoers /etc/sudoers.d/* 2>/dev/null   # nothing
cat ~pfsread/.ssh/authorized_keys            # exactly one line, starting with restrict,command="/usr/local/libexec/pfs-read.sh"
ls -l /usr/local/libexec/pfs-read.sh         # root-owned, 0755, not writable by pfsread
sshd -T -C user=pfsread,host=cacti,addr=<poller address> | grep -Ei 'permituserenvironment|authorizedkeyscommand|forcecommand'
```

पोलर से, पोलर उपयोगकर्ता के रूप में, कॉन्फ़िगर की गई कुंजी और नोड के SSH पोर्ट का उपयोग करें (`<port>` को उस पोर्ट से बदलें):

```sh
ssh -F /dev/null -p <port> -i /etc/cacti/pfs/id_ed25519 -o UserKnownHostsFile=/etc/cacti/pfs/known_hosts -o HostKeyAlias=<endpoint> pfsread@<address> 'id; cat /etc/shadow'
```

उत्तर केवल पढ़ने वाली स्क्रिप्ट का सीमाचिह्न वाला आउटपुट (`#pfs-read 1` … `#pfs-read end`) हो, माँगे गए कमांड का कुछ नहीं। अन्य आउटपुट का अर्थ अनिवार्य कमांड लागू नहीं है; नोड रजिस्ट्री में जोड़ने से पहले ठीक करें। जाँचें कि `PermitUserEnvironment`, `no` हो और कोई `Match` ब्लॉक या `AuthorizedKeysCommand` खाते को दूसरी कुंजी या कमांड न देता हो।

<a id="on-each-ibm-storage-scale-gpfs-node"></a>
## हर IBM Storage Scale (GPFS) नोड पर

1. रीडर के लिए एक अलग खाता बनाएँ, जैसे `pfsread`।
2. [node/pfs-read-gpfs.sh](../../../../node/pfs-read-gpfs.sh) को `/usr/local/libexec/pfs-read-gpfs.sh` पर root स्वामित्व और 0755 मोड में इंस्टॉल करें। यह आर्ग्युमेंट नहीं लेता, `SSH_ORIGINAL_COMMAND` को अनदेखा करता है, केवल पढ़ने वाले `mmpmon -p -s` (`fs_io_s` और `io_s`, कभी `reset` या `vio_s_reset` नहीं), वैकल्पिक `mmdf <fs> -Y` और `mmdiag --version` चलाता है और अनुभाग तथा कुल आउटपुट आकार सीमित रखता है।
3. `~pfsread/.ssh/authorized_keys` में अनिवार्य कमांड कॉन्फ़िगर करें:

   ```
   restrict,command="/usr/local/libexec/pfs-read-gpfs.sh" ssh-ed25519 AAAA... cacti-pfs
   ```

4. **एकल-नोड `mmdf` नियम:** IBM मार्गदर्शन ([mmpmon शोध](../../../research/mmpmon.md)) के अनुसार प्रति फ़ाइल सिस्टम केवल एक नामित कलेक्टर नोड पर `COLLECT_MMDF=1` सक्षम करें और अन्य सभी नोड पर `COLLECT_MMDF=0` सेट करें, ताकि `mmdf` क्षमता लक्ष्यों (`<fs>-OST<nnnn>`, `<fs>-MDT<nnnn>`) का एक ही प्रामाणिक स्रोत रहे जबकि हर नोड अपने स्वतंत्र `mmpmon` काउंटर रिपोर्ट करता रहे।
5. **विशेषाधिकार सीमा:** GPFS नोड पर `mmpmon` के लिए root आवश्यक है; Cacti पोलर के पास कभी root क्रेडेंशियल नहीं होते। संकीर्ण root-स्वामित्व वाले sudoers नियम या स्थानीय कलेक्टर सेवा के माध्यम से नोड पर स्थानीय रूप से `mmpmon` को रैप करें।
6. **सीमाचिह्न अनुबंध (`lib/GpfsBackend.php`):** आउटपुट `#pfs-gpfs 1` से शुरू और `#pfs-gpfs end` पर समाप्त होना चाहिए। समर्थित अनुभाग `== version`, `== mmpmon_fs_io_s`, `== mmpmon_io_s`, `== mmdf`, `== waiters`, `== nsd_stats` और `== rpc_latency` हैं।

<a id="on-each-beegfs-management-or-server-node"></a>
## हर BeeGFS प्रबंधन या सर्वर नोड पर

1. रीडर के लिए एक अलग, बिना विशेषाधिकार वाला खाता बनाएँ, जैसे `pfsread`।
2. [node/pfs-read-beegfs.sh](../../../../node/pfs-read-beegfs.sh) को `/usr/local/libexec/pfs-read-beegfs.sh` पर root स्वामित्व और 0755 मोड में इंस्टॉल करें, और उस root-स्वामित्व वाली स्क्रिप्ट में `BEEGFS_FS_NAME` को पंजीकृत फ़ाइल सिस्टम नाम (1–8 वर्ण, `[A-Za-z0-9_-]`) पर सेट करें।
3. `~pfsread/.ssh/authorized_keys` में अनिवार्य कमांड कॉन्फ़िगर करें:

   ```
   restrict,command="/usr/local/libexec/pfs-read-beegfs.sh" ssh-ed25519 AAAA... cacti-pfs
   ```

4. **पठन पथ विकल्प:** रैपर केवल पढ़ने वाले `beegfs target list` (BeeGFS 8.x) या `beegfs-ctl --listtargets --spaceinfo --state` (BeeGFS 7.4) को चलाता है। `beegfs-mon` चलाने वाली साइटें वैकल्पिक रूप से स्थानीय root-स्वामित्व वाले एक्सपोर्टर से पहले से सीमाचिह्नित `#pfs-beegfs 1` ... `#pfs-beegfs end` फ़ाइल लिखवा सकती हैं और `SNAPSHOT_FILE` को उस नियमित फ़ाइल पर इंगित कर सकती हैं (सिमलिंक अस्वीकार हैं)।
5. **सीमाचिह्न अनुबंध (`lib/BeegfsBackend.php`):** आउटपुट `#pfs-beegfs 1` से शुरू और `#pfs-beegfs end` पर समाप्त होना चाहिए। समर्थित अनुभाग `== version`, `== storage_targets`, `== meta_targets` और `== rpc_latency` हैं। लक्ष्य पंक्तियाँ `target fs=<name> id=<int> reachability=online|probably-offline|offline consistency=GOOD|NEEDS_RESYNC|BAD disk_space_total=<bytes> disk_space_free=<bytes> inodes_total=<n> inodes_free=<n>` और वैकल्पिक प्रति-अंतराल गेज फ़ील्ड का उपयोग करती हैं।

<a id="on-each-cacti-poller-that-reads-nodes"></a>
## नोड पढ़ने वाले हर Cacti पोलर पर

1. निजी कुंजी **SSH कुंजी फ़ाइल** के पथ पर रखें (डिफ़ॉल्ट `/etc/cacti/pfs/id_ed25519`), केवल पोलर उपयोगकर्ता पढ़ सके। प्लगइन इसे कभी बनाता, कॉपी या छापता नहीं। दूसरे उपयोगकर्ता पढ़ सकें तो स्वास्थ्य पृष्ठ चेतावनी देता है।
2. हर नोड की होस्ट कुंजी **ज्ञात होस्ट फ़ाइल** में रखें (डिफ़ॉल्ट `/etc/cacti/pfs/known_hosts`), ठीक उसी एंडपॉइंट नाम से जो दर्ज है। रीडर हल किए पते पर जुड़ता है, `HostKeyAlias` एंडपॉइंट पर रखता है और गायब या बदली कुंजी अस्वीकार करता है। खुद नई कुंजी कभी स्वीकार नहीं करता।
3. रजिस्ट्री में वे नेटवर्क अनुमति दें जहाँ पोलर पहुँच सकता है। नोड एंडपॉइंट का कोई भी पता उनसे बाहर हल हो तो नोड न सहेजा जाता है न पढ़ा जाता है।

<a id="ssh-options"></a>
## SSH विकल्प

रीडर `ssh` में सभी विकल्पों से पहले `-F /dev/null` देता है, इसलिए पोलर उपयोगकर्ता की `~/.ssh/config` और सिस्टम `ssh_config` नहीं पढ़ी जातीं और उनमें कुछ विकल्प जोड़ या बदल नहीं सकता। साइट मान प्लगइन सेटिंग (सेटिंग, समानांतर फ़ाइल सिस्टम) में दें: SSH क्लाइंट पथ, कुंजी फ़ाइल, ज्ञात होस्ट फ़ाइल, कनेक्शन टाइमआउट, पढ़ने का टाइमआउट, अधिकतम प्रतिक्रिया आकार, रीडर बजट और समवर्ती संख्या। पोर्ट और लॉगिन नाम रजिस्ट्री में प्रति नोड सेट होते हैं। इनके बाहर जंप होस्ट या प्रॉक्सी कमांड जैसे विकल्प समर्थित नहीं हैं।
