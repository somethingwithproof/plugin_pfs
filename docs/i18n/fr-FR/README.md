<!-- Source: README.md; SHA256: 7c15f1e71c6819c75806656d0590d10364f4960c0b9749a7402c6f4a05125026 -->

<!-- translations:start -->
[English](../../../README.md) | [简体中文](../zh-CN/README.md) | [हिन्दी](../hi-IN/README.md) | [Español (España)](../es-ES/README.md) | [Español (Latinoamérica)](../es-419/README.md) | [العربية (السعودية)](../ar-SA/README.md) | [Afrikaans](../af-ZA/README.md) | [አማርኛ](../am-ET/README.md) | [العربية (مصر)](../ar-EG/README.md) | [العربية (المغرب)](../ar-MA/README.md) | [Български](../bg-BG/README.md) | [বাংলা](../bn-BD/README.md) | [Bosanski](../bs-BA/README.md) | [Deutsch](../de-DE/README.md) | [Ελληνικά](../el-GR/README.md) | [فارسی](../fa-IR/README.md) | [Filipino](../fil-PH/README.md) | [Français](README.md) | [Français (Maroc)](../fr-MA/README.md) | [Français (Sénégal)](../fr-SN/README.md) | [Hausa](../ha-NG/README.md) | [עברית](../he-IL/README.md) | [Hrvatski](../hr-HR/README.md) | [Bahasa Indonesia](../id-ID/README.md) | [Igbo](../ig-NG/README.md) | [Italiano](../it-IT/README.md) | [日本語](../ja-JP/README.md) | [ქართული](../ka-GE/README.md) | [한국어](../ko-KR/README.md) | [Latviešu](../lv-LV/README.md) | [Malagasy](../mg-MG/README.md) | [मराठी](../mr-IN/README.md) | [Bahasa Melayu](../ms-MY/README.md) | [Nederlands](../nl-NL/README.md) | [Polski](../pl-PL/README.md) | [Português (Brasil)](../pt-BR/README.md) | [Português (Portugal)](../pt-PT/README.md) | [Русский](../ru-RU/README.md) | [Kinyarwanda](../rw-RW/README.md) | [Soomaali](../so-SO/README.md) | [Српски](../sr-RS/README.md) | [Svenska](../sv-SE/README.md) | [Kiswahili](../sw-KE/README.md) | [தமிழ்](../ta-IN/README.md) | [తెలుగు](../te-IN/README.md) | [ไทย](../th-TH/README.md) | [Türkçe](../tr-TR/README.md) | [Українська](../uk-UA/README.md) | [اردو](../ur-PK/README.md) | [Tiếng Việt](../vi-VN/README.md) | [isiXhosa](../xh-ZA/README.md) | [Yorùbá](../yo-NG/README.md) | [繁體中文](../zh-TW/README.md) | [isiZulu](../zu-ZA/README.md)
<!-- translations:end -->

# plugin_pfs

Un plugin Cacti 1.2 qui intègre dans Cacti l'état de santé des systèmes de fichiers parallèles, la capacité, le déséquilibre de remplissage, le débit par cible et les taux d'opérations sur les métadonnées pour Lustre, IBM Storage Scale (GPFS) et BeeGFS derrière une interface unifiée `Backend`. Chaque système de fichiers correspond à un équipement Cacti ordinaire doté de requêtes de données, de graphiques de vue d'ensemble et de cibles à la demande, ainsi que de jauges de synthèse, de sorte que Thold et Maint déclenchent des alertes dessus et les suspendent sans modification.

> **Statut : phases 1 à 3 et primitives de passage à l'échelle exascale implémentées dans le code, pas encore publié.** Les fondations, l'observation Lustre, les alertes et la suspension Maint, les pilotes en lecture seule GPFS et BeeGFS, l'analyse de déséquilibre OST/MDT avec intégration Maint, le cloisonnement des collecteurs de données distants (`replicate_out`, `remote_agent`), les primitives de montée en charge à 100+ Po / exascale (`FramedReportParser`, schéma v4 `value_kib`, `RollupPolicy`, `TopKTracker`, `ShardAssigner`, `BatchUpserter`), l'interface CLI opérateur CasC (`cli/pfs.php`) et les hooks d'écosystème (`abilities_register`, `doctor_register_checks`, `casc_register_providers`) sont implémentés et vérifiés par des tests unitaires, de sécurité et d'intégration sur Cacti jetable. Toutes les exécutions utilisent jusqu'ici des sorties de nœuds simulées par des fixtures plutôt que du matériel réel Lustre, GPFS ou BeeGFS. Restent ouverts avant de taguer une version : les pilotes sur de véritables systèmes de fichiers ([plan pilote](../../pilot-plan.md)), un audit de sécurité externe ([auto-évaluation](../../security-review.md)) et des mesures de montée en charge sur du matériel documenté ([montée en charge](../../research/scale.md)). La version 0.1.0 est préparée dans `INFO` et [CHANGELOG.md](../../../CHANGELOG.md), mais n'est pas encore taguée.

## Rôles d'accès

| Realm | Accès |
| --- | --- |
| Parallel Filesystem View | Pages de supervision existantes. |
| Parallel Filesystem Operator | Supervision, plus la page Opérations et les acquittements personnels de triage. |
| Parallel Filesystem Admin | Accès Opérateur, plus la configuration existante et les actions d'administration. |

Après avoir copié les fichiers de mise à niveau, ouvrez la page Plugins en tant qu'administrateur pour enregistrer
le nouveau realm. Attribuez explicitement le realm Operator sous **Configuration > Users** ou dans les groupes d'utilisateurs.
Les mises à niveau conservent les identifiants de realm et les autorisations existants pour View et Admin. L'accès Admin
hérite de l'accès Operator, et l'accès Operator hérite de l'accès View à chaque requête ;
cela n'ajoute aucune autorisation stockée aux utilisateurs ou aux groupes. Les paramètres du plugin exigent également
l'accès Parallel Filesystem Admin en plus de l'autorisation Settings de Cacti.

Les permissions d'équipement Cacti continuent de limiter les lignes et les actions disponibles pour chaque utilisateur ; les objets non mappés nécessitent un administrateur.
Les identifiants, la configuration, le mappage, la suppression et les autres modifications administratives
restent dans les pages d'administration. Les acquittements ne durent que le temps de la session de l'utilisateur
courant, pendant une heure au maximum et uniquement tant que la même observation reste
fraîche. Les observations nouvelles ou modifiées les invalident. Ils ne marquent jamais une mesure en échec
comme saine et ne suppriment jamais les alertes.

## Pourquoi

Lorsqu'un système de fichiers partagé est lent, les indices sont dispersés sur plusieurs serveurs. Lustre conserve ses compteurs par nœud : `lctl get_param` signale les valeurs « sur le nœud local », de sorte que chaque serveur de stockage d'objets (OSS) et chaque serveur de métadonnées (MDS) ne détient que les chiffres de ses propres cibles. Un opérateur qui analyse un système de fichiers lent a besoin de trois réponses provenant d'endroits différents :

- **Une cible se remplit-elle pendant que d'autres restent vides ?** Le déséquilibre de remplissage modifie l'emplacement des nouveaux fichiers et le moment où une cible donnée vient à manquer d'espace.
- **Quelles cibles ou opérations sont occupées ?** Les compteurs d'octets par cible et les compteurs d'opérations par MDT indiquent si la charge est liée aux données ou aux métadonnées.
- **La supervision elle-même est-elle à jour ?** Un graphique plat n'est rassurant que si le plugin parvenait à voir les serveurs.

Cacti trace des graphiques d'hôtes et applique des seuils aux valeurs avec Thold, et l'organisation GitHub de Cacti ne dispose d'aucun dépôt pour la supervision de Lustre, GPFS ou BeeGFS (recherche effectuée le 2026-11-14). Le plugin comble cette lacune en lisant des valeurs autorisées en lecture seule depuis les nœuds de stockage et en représentant chaque système de fichiers comme un équipement Cacti dont les cibles constituent les index d'une requête de données. Il réutilise les graphiques, les permissions, les collecteurs de données distants, Thold et Maint de Cacti au lieu d'en réimplémenter des versions parallèles.

## Périmètre prévu

| Phase | Périmètre | Statut | Jalons |
|---|---|---|---|
| 0, recherche | Matrice des versions, décision sur l'accès aux nœuds, confirmation du comportement amont, comportement des compteurs et du basculement, mesures de montée en charge | Terminé | [M1](https://github.com/somethingwithproof/plugin_pfs/milestone/1) |
| 1, observation | Inventaire Lustre, capacité et remplissage, déséquilibre OST/MDT (`lib/ImbalanceAnalyzer.php`), intégration Maint (`lib/HealthPage.php`), débit OST, taux d'opérations MDT, graphiques, alertes Thold, page d'état de santé | Implémenté (testé sur fixtures) | [M2](https://github.com/somethingwithproof/plugin_pfs/milestone/2), [M3](https://github.com/somethingwithproof/plugin_pfs/milestone/3), [M4](https://github.com/somethingwithproof/plugin_pfs/milestone/4) |
| 2, distant et passage à l'échelle | Collecte distante cloisonnée par poller (`lib/Reader.php`, `lib/ReplicationRepository.php`, `replicate_out`, `remote_agent`), primitives de montée en charge 100+ Po (hygiène KiB 64 bits + schéma v4 `value_kib`, `lib/RollupPolicy.php`, `lib/TopKTracker.php`, `lib/ShardAssigner.php` + `poller_pfs.php --shard=K/N`, `lib/BatchUpserter.php`), CLI CasC (`cli/pfs.php`), hooks MCP/Doctor/CasC | Implémenté (tests unitaires et intégration CI) | [M5](https://github.com/somethingwithproof/plugin_pfs/milestone/5) |
| 3, backends | Pilotes en lecture seule IBM Storage Scale (GPFS) (`lib/GpfsBackend.php`) et BeeGFS (`lib/BeegfsBackend.php`) enregistrés dans `BackendRegistry::production()` | Implémenté (tests unitaires) | [M6](https://github.com/somethingwithproof/plugin_pfs/milestone/6) |

Principales primitives opérateur et de passage à l'échelle implémentées :

- **Pilotes multi-systèmes de fichiers en lecture seule :** `LustreBackend`, `GpfsBackend` (uniquement `mmpmon` encadré `fs_io_s`/`io_s` avec `reset` interdit, capacité/états des pools `mmdf` et synthèses des attentes) et `BeegfsBackend` (cibles de stockage et de métadonnées BeeGFS 7.4 et 8.x avec conversion exacte des octets en KiO, correspondance des états d'accessibilité/cohérence et sémantique de jauge par intervalle) partageant `lib/FramedReportParser.php`.
- **Déséquilibre, marge disponible et prise en compte de Maint :** `lib/ImbalanceAnalyzer.php` calcule les taux de remplissage OST/MDT, l'écart, l'indice de déséquilibre par écart-type de population, la marge disponible, le contrôle de fraîcheur à un intervalle (`missing_targets`), les indicateurs d'état par cible et un Top-K borné des cibles déséquilibrées. `HealthPage` (`pfs_health.php`) et `CascProvider::health()` exposent les fenêtres de maintenance `Maint` de Cacti et suspendent les avertissements d'échec actifs pendant la maintenance planifiée.
- **Montée en charge 100+ Po et exascale** ([docs/architecture/exascale-scaling.md](../../architecture/exascale-scaling.md)) : conversion décimale exacte d'octets en KiO (`FramedReportParser::bytesToKibInt()`) vérifiée à 500 Po et 2 Eo aux côtés de colonnes `BIGINT UNSIGNED value_kib` (schéma v4) ; agrégations RRD hiérarchiques `Filesystem -> Pool -> Storage Server` avec promotion bornée de cibles opt-in/chaudes/déséquilibrées (`lib/RollupPolicy.php`) ; Top-K borné $O(K)$ des cibles déséquilibrées et synthèses pré-agrégées des jobs/clients lourds (`lib/TopKTracker.php`, sans jamais créer d'équipements ni de RRD par client) ; partitionnement déterministe CRC32 des collecteurs (`lib/ShardAssigner.php`, `php plugins/pfs/poller_pfs.php [--poller=N] [--shard=K/N] [--force] [--debug]`) ; et upserts SQL par lots de 500 lignes avec pagination par curseur clé (`lib/BatchUpserter.php`, `CacheRepository::upsertObservationsBatch()`, `TargetRepository::forFilesystemPage()`).
- **CLI opérateur CasC et hooks d'écosystème :** `cli/pfs.php` prend en charge `export [--format=yaml|xml]`, `validate <file> [--format=yaml|xml]`, `plan <file> [--format=yaml|xml] [--output=text|json]`, `apply <file> --confirm=<PLAN_HASH> [--format=yaml|xml]` et `health [--format=text|json]` sans aucune dépendance Composer externe. `setup.php` et `lib/EcosystemIntegration.php` enregistrent `abilities_register` (`pfs-list-filesystems`, `pfs-get-imbalance`, `pfs-get-health` ; en lecture seule, conditionné à `Parallel Filesystem View` et aux permissions d'équipement Cacti), `doctor_register_checks` (`pfs_schema`, `pfs_reader_freshness`, `pfs_capacity_imbalance`), `casc_register_providers`, `replicate_out` et `remote_agent`.

Hors périmètre : toute opération d'écriture, d'effacement, de réinitialisation ou de réglage sur un nœud ou un système de fichiers ; un moteur d'alertes propre au plugin ; un démon ou un protocole réseau personnalisé ; des équipements ou RRD Cacti par job ou par client ; des modifications du cœur de Cacti, de Thold ou de Maint.

## Cibles de compatibilité

| Composant | Cible |
|---|---|
| Cacti | 1.2.31 ou ultérieure, sans correctif du cœur |
| Base de données | MariaDB. MySQL nécessite une version de Cacti postérieure à la 1.2.31 |
| PHP | 8.2 ou ultérieure ; `setup.php`, `poller_pfs.php` et `cli/pfs.php` restent analysables sous 8.0 afin qu'un environnement d'exécution non pris en charge reçoive un refus plutôt qu'une interface Cacti cassée |
| Lustre | Code source et manuels vérifiés en version 2.17.0 ; testé sur fixtures |
| GPFS, BeeGFS | Pilotes en lecture seule IBM Storage Scale (GPFS) 5.x `mmpmon`/`mmdf` et BeeGFS 7.4 / 8.x implémentés et testés sur fixtures |
| Thold, Maint | Thold 1.8.2 et Maint 1.3, inchangés |

## Conception

- [docs/architecture/exascale-scaling.md](../../architecture/exascale-scaling.md) documente l'architecture de télémétrie à deux niveaux pour 100+ Po / exascale (niveau serveur + agrégation + Top-K dans Cacti/`plugin_pfs` associé à une télémétrie client hors bande LDMS/Darshan/TOKIO) ainsi que son contexte dans la littérature académique.
- [docs/PLAN.md](../../PLAN.md) constitue le plan complet : architecture, faits amont sur lesquels il s'appuie (avec les sources et ce qui reste non vérifié), sémantique des compteurs, modèle d'état, frontières de sécurité, arithmétique de performance, tests et risques.
- [docs/operator-guide.md](../../operator-guide.md) couvre l'installation, les graphiques et valeurs, la mise à niveau, la sauvegarde et la restauration, la désinstallation et le dépannage ; [docs/alerting.md](../../alerting.md) couvre Thold et Maint.
- [docs/node-setup.md](../../node-setup.md) décrit comment préparer un serveur Lustre et un poller pour le lecteur.
- [docs/decisions/](../../decisions) rassemble les dossiers de décision d'architecture pour les choix déjà arrêtés.
- [docs/REQUIREMENTS.md](../../REQUIREMENTS.md) associe chaque identifiant d'exigence à son ticket.

```mermaid
flowchart LR
    N["Serveurs de stockage : Lustre OSS/MDS, GPFS NSD, BeeGFS"] -->|requête fixe en lecture seule| S["Lecteur cloisonné par poller et partitionné"]
    S --> B["BatchUpserter + cache KiB 64 bits"]
    B --> R["RollupPolicy + TopKTracker + ImbalanceAnalyzer"]
    B --> SS["Entrée du script server"]
    R --> ECO["CLI CasC, capacités MCP, contrôles Doctor"]
    SS -->|poller_output| T["Thold et Maint"]
    SS --> RRD[("RRD Cacti : FS/Pool/Server + cibles opt-in")]
    RRD --> G["Graphiques et permissions Cacti"]
```

## Suivi des travaux

- **Les jalons** suivent ceux du plan. Chacun dispose d'un ticket épique listant ses sous-tickets et ses preuves de clôture.
- **Les tickets** sont typés par étiquette : `type: requirement`, `type: research`, `type: decision`, `type: epic`. Les tickets d'exigence énoncent des exigences numérotées et testables (`REQ-AREA-NNN`) ainsi que des critères d'acceptation.
- **Les étiquettes** portent également `area:`, `phase:`, `priority:` et `status:`. Voir [CONTRIBUTING.md](../../../CONTRIBUTING.md#labels).
- Le [tableau de projet](https://github.com/users/somethingwithproof/projects/11) affiche l'ensemble des tickets à travers les jalons.

## Contribution

Consultez [CONTRIBUTING.md](../../../CONTRIBUTING.md). Les commits nécessitent une signature DCO. Les discussions de conception ont lieu sur les tickets ; les décisions ouvertes portent l'étiquette `type: decision`.

## Sécurité

Signalez les vulnérabilités de manière privée ; consultez [SECURITY.md](../../../SECURITY.md).

## Licence

GNU General Public License v2.0, la même licence que Cacti et ses plugins. Voir [LICENSE](../../../LICENSE).
