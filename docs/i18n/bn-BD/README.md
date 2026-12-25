<!-- Source: README.md; SHA256: 7c15f1e71c6819c75806656d0590d10364f4960c0b9749a7402c6f4a05125026 -->

<!-- translations:start -->
[English](../../../README.md) | [简体中文](../zh-CN/README.md) | [हिन्दी](../hi-IN/README.md) | [Español (España)](../es-ES/README.md) | [Español (Latinoamérica)](../es-419/README.md) | [العربية (السعودية)](../ar-SA/README.md) | [Afrikaans](../af-ZA/README.md) | [አማርኛ](../am-ET/README.md) | [العربية (مصر)](../ar-EG/README.md) | [العربية (المغرب)](../ar-MA/README.md) | [Български](../bg-BG/README.md) | [বাংলা](README.md) | [Bosanski](../bs-BA/README.md) | [Deutsch](../de-DE/README.md) | [Ελληνικά](../el-GR/README.md) | [فارسی](../fa-IR/README.md) | [Filipino](../fil-PH/README.md) | [Français](../fr-FR/README.md) | [Français (Maroc)](../fr-MA/README.md) | [Français (Sénégal)](../fr-SN/README.md) | [Hausa](../ha-NG/README.md) | [עברית](../he-IL/README.md) | [Hrvatski](../hr-HR/README.md) | [Bahasa Indonesia](../id-ID/README.md) | [Igbo](../ig-NG/README.md) | [Italiano](../it-IT/README.md) | [日本語](../ja-JP/README.md) | [ქართული](../ka-GE/README.md) | [한국어](../ko-KR/README.md) | [Latviešu](../lv-LV/README.md) | [Malagasy](../mg-MG/README.md) | [मराठी](../mr-IN/README.md) | [Bahasa Melayu](../ms-MY/README.md) | [Nederlands](../nl-NL/README.md) | [Polski](../pl-PL/README.md) | [Português (Brasil)](../pt-BR/README.md) | [Português (Portugal)](../pt-PT/README.md) | [Русский](../ru-RU/README.md) | [Kinyarwanda](../rw-RW/README.md) | [Soomaali](../so-SO/README.md) | [Српски](../sr-RS/README.md) | [Svenska](../sv-SE/README.md) | [Kiswahili](../sw-KE/README.md) | [தமிழ்](../ta-IN/README.md) | [తెలుగు](../te-IN/README.md) | [ไทย](../th-TH/README.md) | [Türkçe](../tr-TR/README.md) | [Українська](../uk-UA/README.md) | [اردو](../ur-PK/README.md) | [Tiếng Việt](../vi-VN/README.md) | [isiXhosa](../xh-ZA/README.md) | [Yorùbá](../yo-NG/README.md) | [繁體中文](../zh-TW/README.md) | [isiZulu](../zu-ZA/README.md)
<!-- translations:end -->

# plugin_pfs

এটি একটি Cacti 1.2 প্লাগইন, যা একটি সমন্বিত `Backend` ইন্টারফেসের পেছনে থাকা Lustre, IBM Storage Scale (GPFS) এবং BeeGFS জুড়ে প্যারালাল ফাইলসিস্টেমের অবস্থা, ধারণক্ষমতা, ফিল ইমব্যাল্যান্স, প্রতি-টার্গেট থ্রুপুট এবং মেটাডেটা অপারেশনের হার Cacti-তে নিয়ে আসে। প্রতিটি ফাইলসিস্টেম ডেটা কোয়েরি, ওভারভিউ ও চাহিদা অনুযায়ী টার্গেট গ্রাফ এবং সারাংশ গেজসহ একটি সাধারণ Cacti ডিভাইসে ম্যাপ হয়, ফলে Thold এবং Maint কোনো পরিবর্তন ছাড়াই অ্যালার্ট দেয় ও তা সাময়িকভাবে বন্ধ রাখে।

> **অবস্থা: ধাপ ১ থেকে ৩ এবং এক্সাস্কেল স্কেলিং প্রিমিটিভ কোডে বাস্তবায়িত হয়েছে, তবে এখনো রিলিজ হয়নি।** ভিত্তি, Lustre পর্যবেক্ষণ, অ্যালার্টিং ও Maint সাপ্রেশন, GPFS এবং BeeGFS রিড-অনলি ড্রাইভার, Maint সমন্বয়সহ OST/MDT ইমব্যাল্যান্স বিশ্লেষণ, রিমোট ডেটা কালেক্টর স্কোপিং (`replicate_out`, `remote_agent`), 100+ PB / এক্সাস্কেল স্কেলিং প্রিমিটিভ (`FramedReportParser`, স্কিমা v4 `value_kib`, `RollupPolicy`, `TopKTracker`, `ShardAssigner`, `BatchUpserter`), CasC অপারেটর CLI (`cli/pfs.php`), এবং ইকোসিস্টেম হুক (`abilities_register`, `doctor_register_checks`, `casc_register_providers`) বাস্তবায়িত হয়েছে এবং ইউনিট, নিরাপত্তা ও ডিসপোজেবল-Cacti ইন্টিগ্রেশন টেস্টের মাধ্যমে যাচাই করা হয়েছে। এখন পর্যন্ত প্রতিটি রান লাইভ Lustre, GPFS বা BeeGFS হার্ডওয়্যারের পরিবর্তে ফিক্সচার নোড আউটপুট ব্যবহার করে। রিলিজ ট্যাগ করার আগে এখনো যা বাকি আছে: বাস্তব ফাইলসিস্টেমে পাইলট পরীক্ষা ([পাইলট পরিকল্পনা](../../pilot-plan.md)), বাহ্যিক নিরাপত্তা পর্যালোচনা ([স্ব-পর্যালোচনা](../../security-review.md)), এবং নথিভুক্ত হার্ডওয়্যারে স্কেল পরিমাপ ([স্কেল](../../research/scale.md))। সংস্করণ 0.1.0 `INFO` এবং [CHANGELOG.md](../../../CHANGELOG.md)-এ প্রস্তুত করা হয়েছে, তবে এখনো ট্যাগ করা হয়নি।

## অ্যাক্সেস ভূমিকা

| রিয়েলম | অ্যাক্সেস |
| --- | --- |
| প্যারালাল ফাইলসিস্টেম ভিউ (Parallel Filesystem View) | বিদ্যমান মনিটরিং পৃষ্ঠাগুলো। |
| প্যারালাল ফাইলসিস্টেম অপারেটর (Parallel Filesystem Operator) | মনিটরিং এবং সেই সাথে অপারেশনস পৃষ্ঠা ও ব্যক্তিগত ট্রায়াজ স্বীকৃতি। |
| প্যারালাল ফাইলসিস্টেম অ্যাডমিন (Parallel Filesystem Admin) | অপারেটর অ্যাক্সেস এবং সেই সাথে বিদ্যমান কনফিগারেশন ও প্রশাসনিক কার্যক্রম। |

আপগ্রেড ফাইলগুলো কপি করার পর, নতুন রিয়েলম নিবন্ধন করতে অ্যাডমিনিস্ট্রেটর হিসেবে Plugins পৃষ্ঠাটি খুলুন।
**Configuration > Users** অথবা ইউজার গ্রুপের অধীনে সুনির্দিষ্টভাবে Operator রিয়েলমটি বরাদ্দ করুন।
আপগ্রেডের ফলে বিদ্যমান View এবং Admin রিয়েলম আইডি ও অনুমোদনগুলো অপরিবর্তিত থাকে। প্রতিটি অনুরোধে
Admin অ্যাক্সেস স্বয়ংক্রিয়ভাবে Operator অ্যাক্সেস পায় এবং Operator অ্যাক্সেস View অ্যাক্সেস পায়;
এটি ব্যবহারকারী বা গ্রুপের জন্য সংরক্ষিত অনুমোদনে নতুন কিছু যোগ করে না। প্লাগইন সেটিংসের জন্য
Cacti-এর Settings অনুমতির পাশাপাশি Parallel Filesystem Admin অ্যাক্সেসও প্রয়োজন।

Cacti ডিভাইসের অনুমতিগুলো এখনো প্রতিটি ব্যবহারকারীর জন্য উপলব্ধ সারি এবং কার্যক্রম সীমাবদ্ধ রাখে; আনম্যাপড অবজেক্টগুলোর জন্য একজন অ্যাডমিনিস্ট্রেটর প্রয়োজন।
ক্রেডেনশিয়াল, কনফিগারেশন, ম্যাপিং, মুছে ফেলা এবং অন্যান্য প্রশাসনিক পরিবর্তনগুলো
প্রশাসনিক পৃষ্ঠাগুলোতেই থাকে। স্বীকৃতিগুলো কেবল বর্তমান
ব্যবহারকারীর সেশনেই, সর্বোচ্চ এক ঘণ্টার জন্য এবং কেবল একই পর্যবেক্ষণ সতেজ
থাকা পর্যন্ত স্থায়ী হয়। নতুন বা পরিবর্তিত পর্যবেক্ষণ এগুলোকে বাতিল করে দেয়। এগুলো কখনোই একটি ব্যর্থ
পরিমাপকে সুস্থ হিসেবে চিহ্নিত করে না বা অ্যালার্ট বন্ধ করে না।

## কেন প্রয়োজন

যখন একটি শেয়ার্ড ফাইলসিস্টেম ধীর হয়ে যায়, তখন তার প্রমাণগুলো বিভিন্ন সার্ভারে ছড়িয়ে থাকে। Lustre প্রতিটি নোডে তার কাউন্টারগুলো রাখে: `lctl get_param` "স্থানীয় নোডের" মানগুলো রিপোর্ট করে, তাই প্রতিটি অবজেক্ট স্টোরেজ সার্ভার (OSS) এবং মেটাডেটা সার্ভার (MDS) কেবল তার নিজস্ব টার্গেটগুলোর সংখ্যাই ধারণ করে। একটি ধীরগতির ফাইলসিস্টেম তদন্তকারী একজন অপারেটরের বিভিন্ন স্থান থেকে তিনটি উত্তর জানা প্রয়োজন:

- **অন্যান্য টার্গেট খালি থাকা অবস্থায় কি কোনো একটি টার্গেট ভরে যাচ্ছে?** ফিল ইমব্যাল্যান্স নির্ধারণ করে নতুন ফাইল কোথায় জমা হবে এবং কখন একটি একক টার্গেটের জায়গা শেষ হয়ে যাবে।
- **কোন টার্গেট বা অপারেশনগুলো ব্যস্ত?** প্রতি-টার্গেট বাইট কাউন্টার এবং প্রতি-MDT অপারেশন কাউন্টার দেখায় যে লোডটি ডেটা-নির্ভর নাকি মেটাডেটা-নির্ভর।
- **মনিটরিং ব্যবস্থাটি নিজেই কি হালনাগাদ রয়েছে?** একটি সমতল গ্রাফ কেবল তখনই আশ্বস্ত করে যখন প্লাগইনটি সার্ভারগুলোকে দেখতে পায়।

Cacti হোস্টগুলোর গ্রাফ তৈরি করে এবং Thold-এর মাধ্যমে মানের থ্রেশহোল্ড নির্ধারণ করে, এবং Cacti GitHub সংস্থায় Lustre, GPFS, বা BeeGFS মনিটরিংয়ের জন্য কোনো রিপোজিটরি নেই (২০২৬-১১-১৪ তারিখে অনুসন্ধানকৃত)। স্টোরেজ নোডগুলো থেকে অনুমোদিত, কেবল পাঠযোগ্য মান পড়ে এবং প্রতিটি ফাইলসিস্টেমকে একটি Cacti ডিভাইস হিসেবে উপস্থাপন করে (যার টার্গেটগুলো একটি ডেটা কোয়েরির ইনডেক্স হিসেবে থাকে) এই প্লাগইনটি সেই শূন্যস্থান পূরণ করে। এটি সমান্তরাল কোনো ব্যবস্থা তৈরি না করেই Cacti-এর গ্রাফিং, অনুমতি, রিমোট ডেটা কালেক্টর, Thold এবং Maint পুনরায় ব্যবহার করে।

## পরিকল্পিত পরিধি

| ধাপ | পরিধি | অবস্থা | মাইলফলক |
|---|---|---|---|
| ০, গবেষণা | রিলিজ ম্যাট্রিক্স, নোড অ্যাক্সেস সিদ্ধান্ত, আপস্ট্রিম আচরণ নিশ্চিতকরণ, কাউন্টার এবং ফেইলওভার আচরণ, স্কেল পরিমাপ | সম্পন্ন | [M1](https://github.com/somethingwithproof/plugin_pfs/milestone/1) |
| ১, পর্যবেক্ষণ | Lustre ইনভেন্টরি, ধারণক্ষমতা ও ফিল, OST/MDT ইমব্যাল্যান্স (`lib/ImbalanceAnalyzer.php`), Maint সমন্বয় (`lib/HealthPage.php`), OST থ্রুপুট, MDT অপারেশন হার, গ্রাফ, Thold অ্যালার্টিং, স্বাস্থ্য পৃষ্ঠা | বাস্তবায়িত (ফিক্সচার-পরীক্ষিত) | [M2](https://github.com/somethingwithproof/plugin_pfs/milestone/2), [M3](https://github.com/somethingwithproof/plugin_pfs/milestone/3), [M4](https://github.com/somethingwithproof/plugin_pfs/milestone/4) |
| ২, রিমোট ও স্কেল | পোলার-স্কোপড রিমোট সংগ্রহ (`lib/Reader.php`, `lib/ReplicationRepository.php`, `replicate_out`, `remote_agent`), 100+ PB স্কেলিং প্রিমিটিভ (৬৪-বিট KiB হাইজিন + স্কিমা v4 `value_kib`, `lib/RollupPolicy.php`, `lib/TopKTracker.php`, `lib/ShardAssigner.php` + `poller_pfs.php --shard=K/N`, `lib/BatchUpserter.php`), CasC CLI (`cli/pfs.php`), MCP/Doctor/CasC হুক | বাস্তবায়িত (ইউনিট ও CI ইন্টিগ্রেশন পরীক্ষিত) | [M5](https://github.com/somethingwithproof/plugin_pfs/milestone/5) |
| ৩, ব্যাকএন্ড | `BackendRegistry::production()`-এ নিবন্ধিত রিড-অনলি IBM Storage Scale (GPFS) (`lib/GpfsBackend.php`) এবং BeeGFS (`lib/BeegfsBackend.php`) ড্রাইভার | বাস্তবায়িত (ইউনিট-পরীক্ষিত) | [M6](https://github.com/somethingwithproof/plugin_pfs/milestone/6) |

বাস্তবায়িত মূল অপারেটর এবং স্কেলিং প্রিমিটিভসমূহ:

- **মাল্টি-ফাইলসিস্টেম রিড-অনলি ড্রাইভার:** `lib/FramedReportParser.php` শেয়ার করা `LustreBackend`, `GpfsBackend` (কেবল ফ্রেমযুক্ত `mmpmon` `fs_io_s`/`io_s` যেখানে `reset` নিষিদ্ধ, `mmdf` পুল ধারণক্ষমতা/অবস্থা এবং ওয়েটার সারাংশ), এবং `BeegfsBackend` (নির্ভুল বাইট-থেকে-KiB রূপান্তর, পৌঁছানোযোগ্যতা/সামঞ্জস্যের অবস্থা ম্যাপিং এবং প্রতি-ব্যবধান গেজ শব্দার্থসহ BeeGFS 7.4 ও 8.x স্টোরেজ/মেটাডেটা টার্গেট)।
- **ইমব্যাল্যান্স, হেডরুম এবং Maint সচেতনতা:** `lib/ImbalanceAnalyzer.php` OST/MDT ফিল অনুপাত, স্প্রেড, পপুলেশন স্ট্যান্ডার্ড ডেভিয়েশন ইমব্যাল্যান্স সূচক, হেডরুম, ১-ব্যবধান সতেজতা প্রয়োগ (`missing_targets`), প্রতি-টার্গেট স্ট্যাটাস ফ্ল্যাগ এবং সীমাবদ্ধ Top-K স্কিউড টার্গেট গণনা করে। `HealthPage` (`pfs_health.php`) এবং `CascProvider::health()` Cacti `Maint` রক্ষণাবেক্ষণ উইন্ডো প্রদর্শন করে এবং নির্ধারিত রক্ষণাবেক্ষণের সময় সক্রিয় ব্যর্থতার সতর্কতা দমন করে।
- **100+ PB এবং এক্সাস্কেল স্কেলিং** ([docs/architecture/exascale-scaling.md](../../architecture/exascale-scaling.md)): স্কিমা v4-এ `BIGINT UNSIGNED value_kib` কলামসহ 500 PB এবং 2 EB-তে যাচাইকৃত নির্ভুল দশমিক বাইট-থেকে-KiB রূপান্তর (`FramedReportParser::bytesToKibInt()`); সীমাবদ্ধ অপ্ট-ইন/হট/স্কিউড টার্গেট প্রমোশনসহ স্তরবিন্যাসকৃত `Filesystem -> Pool -> Storage Server` RRD রোলআপ (`lib/RollupPolicy.php`); সীমাবদ্ধ $O(K)$ Top-K স্কিউড টার্গেট এবং প্রি-অ্যাগ্রিগেটেড ভারী জব/ক্লায়েন্ট সারাংশ (`lib/TopKTracker.php`, কখনোই প্রতি-ক্লায়েন্ট ডিভাইস বা RRD তৈরি করে না); নির্ধারক CRC32 কালেক্টর শার্ডিং (`lib/ShardAssigner.php`, `php plugins/pfs/poller_pfs.php [--poller=N] [--shard=K/N] [--force] [--debug]`); এবং ৫০০-সারির ব্যাচড SQL আপসার্ট ও কীসেট পেজিনেশন (`lib/BatchUpserter.php`, `CacheRepository::upsertObservationsBatch()`, `TargetRepository::forFilesystemPage()`)।
- **অপারেটর CasC CLI এবং ইকোসিস্টেম হুক:** `cli/pfs.php` শূন্য বাহ্যিক Composer নির্ভরতা নিয়ে `export [--format=yaml|xml]`, `validate <file> [--format=yaml|xml]`, `plan <file> [--format=yaml|xml] [--output=text|json]`, `apply <file> --confirm=<PLAN_HASH> [--format=yaml|xml]`, এবং `health [--format=text|json]` সমর্থন করে। `setup.php` এবং `lib/EcosystemIntegration.php` নিবন্ধন করে `abilities_register` (`pfs-list-filesystems`, `pfs-get-imbalance`, `pfs-get-health`; কেবল-পাঠযোগ্য, `Parallel Filesystem View` এবং Cacti ডিভাইস অনুমতি দ্বারা নিয়ন্ত্রিত), `doctor_register_checks` (`pfs_schema`, `pfs_reader_freshness`, `pfs_capacity_imbalance`), `casc_register_providers`, `replicate_out`, এবং `remote_agent`।

পরিধির বাইরে: কোনো নোড বা ফাইলসিস্টেমে লেখা, ক্লিয়ার করা, রিসেট করা বা টিউনিং অপারেশন; প্লাগইন-নিয়ন্ত্রিত অ্যালার্টিং ইঞ্জিন; কাস্টম ডেমন বা নেটওয়ার্ক প্রোটোকল; প্রতি-জব বা প্রতি-ক্লায়েন্ট Cacti ডিভাইস/RRD; Cacti কোর, Thold, বা Maint-এ কোনো পরিবর্তন।

## সামঞ্জস্যের লক্ষ্যমাত্রা

| উপাদান | লক্ষ্যমাত্রা |
|---|---|
| Cacti | 1.2.31 বা পরবর্তী, কোনো কোর প্যাচ ছাড়া |
| ডাটাবেস | MariaDB। MySQL-এর জন্য 1.2.31-এর চেয়ে নতুন Cacti সংস্করণ প্রয়োজন |
| PHP | 8.2 বা পরবর্তী; `setup.php`, `poller_pfs.php`, এবং `cli/pfs.php` 8.0 সংস্করণেও পার্সযোগ্য থাকে যাতে অসমর্থিত রানটাইম ভেঙে যাওয়া Cacti UI-এর পরিবর্তে একটি প্রত্যাখ্যান বার্তা পায় |
| Lustre | 2.17.0-এ সোর্স এবং ম্যানুয়াল যাচাইকৃত; ফিক্সচার-পরীক্ষিত |
| GPFS, BeeGFS | IBM Storage Scale (GPFS) 5.x `mmpmon`/`mmdf` এবং BeeGFS 7.4 / 8.x রিড-অনলি ড্রাইভার বাস্তবায়িত ও ফিক্সচার-পরীক্ষিত |
| Thold, Maint | Thold 1.8.2 এবং Maint 1.3, অপরিবর্তিত |

## নকশা

- [docs/architecture/exascale-scaling.md](../../architecture/exascale-scaling.md) দ্বি-স্তর বিশিষ্ট 100+ PB / এক্সাস্কেল টেলিমেট্রি আর্কিটেকচার (আউট-অব-ব্যান্ড LDMS/Darshan/TOKIO ক্লায়েন্ট টেলিমেট্রির সাথে যুক্ত Cacti/`plugin_pfs` সার্ভার + রোলআপ + Top-K স্তর) এবং এর একাডেমিক সাহিত্য প্রেক্ষাপট নথিভুক্ত করে।
- [docs/PLAN.md](../../PLAN.md) হলো পূর্ণাঙ্গ পরিকল্পনা: আর্কিটেকচার, যে আপস্ট্রিম তথ্যের ওপর এটি নির্ভর করে (উৎসসহ এবং যা এখনো যাচাই করা হয়নি), কাউন্টারের অর্থ, স্টেট মডেল, নিরাপত্তা সীমা, পারফরম্যান্স হিসাব, টেস্টিং এবং ঝুঁকি।
- [docs/operator-guide.md](../../operator-guide.md) ইনস্টল, গ্রাফ ও মান, আপগ্রেড, ব্যাকআপ ও পুনরুদ্ধার, আনইনস্টল এবং সমস্যা সমাধান কভার করে; [docs/alerting.md](../../alerting.md) Thold এবং Maint কভার করে।
- [docs/node-setup.md](../../node-setup.md) রিডারের জন্য একটি Lustre সার্ভার এবং একটি পোলার কীভাবে প্রস্তুত করতে হবে তা বর্ণনা করে।
- [docs/decisions/](../../decisions) ইতিমধ্যে নেওয়া সিদ্ধান্তগুলোর জন্য আর্কিটেকচার ডিসিশন রেকর্ড ধারণ করে।
- [docs/REQUIREMENTS.md](../../REQUIREMENTS.md) প্রতিটি রিকোয়ারমেন্ট আইডিকে তার ইস্যুর সাথে ম্যাপ করে।

```mermaid
flowchart LR
    N[স্টোরেজ সার্ভার: Lustre OSS/MDS, GPFS NSD, BeeGFS] -->|নির্দিষ্ট কেবল-পাঠযোগ্য অনুরোধ| S[পোলার-স্কোপড ও শার্ডেড রিডার]
    S --> B[BatchUpserter + ৬৪-বিট KiB ক্যাশ]
    B --> R[RollupPolicy + TopKTracker + ImbalanceAnalyzer]
    B --> SS[স্ক্রিপ্ট সার্ভার ইনপুট]
    R --> ECO[CasC CLI, MCP সক্ষমতা, Doctor পরীক্ষা]
    SS -->|poller_output| T[Thold এবং Maint]
    SS --> RRD[(Cacti RRDসমূহ: FS/Pool/Server + অপ্ট-ইন টার্গেট)]
    RRD --> G[Cacti গ্রাফ এবং অনুমতি]
```

## কাজ যেভাবে ট্র্যাক করা হয়

- **মাইলফলক** পরিকল্পনার মাইলফলকগুলো অনুসরণ করে। প্রতিটির একটি এপিক ইস্যু রয়েছে যেখানে এর সাব-ইস্যু এবং প্রস্থানের প্রমাণ তালিকাভুক্ত থাকে।
- **ইস্যুগুলো** লেবেল অনুযায়ী শ্রেণীবদ্ধ করা হয়: `type: requirement`, `type: research`, `type: decision`, `type: epic`। রিকোয়ারমেন্ট ইস্যুগুলোতে নম্বরযুক্ত, পরীক্ষাযোগ্য রিকোয়ারমেন্ট (`REQ-AREA-NNN`) এবং গ্রহণের মানদণ্ড উল্লেখ থাকে।
- **লেবেলগুলোতে** `area:`, `phase:`, `priority:`, এবং `status:` থাকে। দেখুন [CONTRIBUTING.md](../../../CONTRIBUTING.md#labels)।
- [প্রজেক্ট বোর্ড](https://github.com/users/somethingwithproof/projects/11) সব মাইলফলকের সমস্ত ইস্যু প্রদর্শন করে।

## অবদান রাখা

[CONTRIBUTING.md](../../../CONTRIBUTING.md) পড়ুন। কমিটগুলোর জন্য DCO সাইন-অফ প্রয়োজন। নকশা সংক্রান্ত আলোচনা ইস্যুগুলোতে হয়; অমীমাংসিত সিদ্ধান্তগুলোতে `type: decision` লেবেল থাকে।

## নিরাপত্তা

দুর্বলতাগুলো ব্যক্তিগতভাবে রিপোর্ট করুন; দেখুন [SECURITY.md](../../../SECURITY.md)।

## লাইসেন্স

GNU General Public License v2.0, যা Cacti এবং এর প্লাগইনগুলোর মতো একই লাইসেন্স। দেখুন [LICENSE](../../../LICENSE)।
