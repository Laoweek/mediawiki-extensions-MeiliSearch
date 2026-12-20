# MeiliSearch

用 [Meilisearch](https://www.meilisearch.com) 作为 MediaWiki 1.47 的搜索后端。一个小小的服务进程，就能让 wiki 上所有搜索框、搜索结果页和搜索 API 变得快速、容错拼写并理解语言。

扩展不针对任何特定的 wiki。它索引的内容全部来自每个 wiki 都有的数据（标题、重定向、显示标题、章节标题、分类、正文和上传文件的文字），所有与站点相关的选择都是设置项。它替换 MediaWiki 自带的数据库搜索，不需要 Elasticsearch，也不需要 Java。

[English](README.md)

## 读者得到什么

| 入口 | 行为 |
|---|---|
| 所有皮肤的搜索框建议，以及 VisualEditor 和 WikiEditor 的链接对话框 | 输入时匹配标题、重定向或显示标题中的任意一个词，容错拼写。命中重定向时，建议项就是这个重定向，皮肤会显示"重定向自"。语言变体（例如繁体和简体中文）在一次请求里都能匹配，中文 wiki 还支持拼音和拼音首字母 |
| 在搜索框按回车 | 忽略大小写、全半角、空格、标点、字形变体和拉丁字母的变音符号（`miguel bose` 能找到 "Miguel Bosé"）之后，如果文字恰好对应一个页面，直接打开该页面。否则，如果文字是章节标题，或者是章节标题开头的编号（标题"7-4 夜渡"的 `7-4`），并且只有一个页面有这样的章节，打开该章节。否则显示搜索结果。不带名字空间前缀时，只查找内容名字空间 |
| Special:Search | 一个统一排序的结果列表。每条结果说明命中的原因："（重定向自 X）"，或者带章节链接的"（章节 Y）"，摘要取自命中的章节。页面名称的其他词形也能命中（`overdosing` 能找到 "Overdose"）。可以按最后编辑时间或创建时间排序（Special:Search 用 `sort=`，API 用 `srsort=`：`last_edit_desc`、`last_edit_asc`、`create_timestamp_desc`、`create_timestamp_asc`）。结果只靠容错拼写命中时，"您是不是要找"给出纠正了拼写错误的查询。没有结果时，显示最匹配的页面名称的结果，并注明按原样输入的查询没有结果 |
| 搜索语法 | `"精确短语"`、`-排除`、`intitle:`、`prefix:`、`Help:` 这样的名字空间前缀、`all:`，以及筛选关键字 `incategory:`、`hastemplate:`、`linksto:`、`subpageof:`、`inlanguage:` 和 `contentmodel:`。筛选关键字可以组合使用，除 `subpageof:` 外都可以加 `-` 取反 |
| API | `list=search`（支持除 `title` 以外的所有 `srwhat` 值）、`opensearch`、`list=prefixsearch`，以及 REST 接口 `search/title` 和 `search/page` |

名称与查询完全相同的页面（按回车比较名称的方式比较）排在最前。其他页面按命中查询词的多少、词与词的距离以及命中的位置排序：名称先于章节标题、首段、分类、正文，以及表格和图片说明这类辅助文字。4 到 8 个字母的词可以有一处拼写错误，更长的词可以有两处，数字必须完全一致。命中程度相同时，属于排名更高分类的页面靠前（`$wgMeiliSearchCategoryRanks`），用 [Disambiguator](https://www.mediawiki.org/wiki/Extension:Disambiguator) 的 `__DISAMBIG__` 标记的消歧义页排在最后。仍然相同时，被更多页面链接的页面靠前，所以在以读者所输入文字开头的标题中，链接最多的那个最先被推荐。

## 编辑者得到什么

- 编辑几秒钟后就能搜到。索引直接使用 MediaWiki 保存编辑时已经生成的渲染结果，模板的修改会传到所有使用它的页面。
- `Special:SearchMisses` 列出最近 7、30 或 90 天里最常见的无结果搜索，一键查看当前结果，一键创建页面或重定向。需要 `meilisearch-misses` 权限，默认自动确认用户就有。管理员还可以移除条目（`meilisearch-dismiss-misses`）。
- 索引什么由 MediaWiki 自己的约定决定：同一名字空间内的重定向是别名，带 `navigation-not-searchable` 类的元素不进索引，表格和带 `searchaux` 类的元素算作辅助文字。

## 运维得到什么

- 不需要手动管理索引，也不需要 cron 条目。Sync 会创建并构建索引，在设置或扩展变化时于后台重建，不中断搜索地换上新索引，并修复偏差。搜索、编辑或状态页发现它有工作时，它在 MediaWiki 的任务队列中以每次 20 秒的任务运行。大型 wiki 可以用 cron 运行 `maintenance/run.php MeiliSearch:Sync`，做同样的工作，每次约 4 分钟。每次运行在主机内存不足时都会提前停止，下一次运行接着做。有一种情况需要手动处理：一次构建有不止几个页面失败时，Sync 不再重试，`Special:SearchStatus` 会显示出来。排除原因后运行 `MeiliSearch:Sync --rebuild`（见 [docs/operations.md](docs/operations.md#failed-build-guard)，英文）。
- `Special:SearchStatus` 和 `api.php?action=query&meta=meilisearchstatus` 显示搜索是否正常以及原因：服务器版本和延迟、构建进度、文档数与页面数的对比、最近一次同步和最近一次错误。
- Meilisearch 宕机或变慢时，搜索由没有本扩展时 MediaWiki 会用的数据库搜索来回答。服务器无法连接或出错时，或者 30 秒内有 3 个请求超时时，断路器在 30 秒内不再尝试，所以出故障的服务器不会拖慢每一次搜索，而繁忙的服务器偶尔一次回答迟了也不会让搜索全部切走。由任一后端回答的搜索响应都带有响应头 `X-Search-Backend: meilisearch` 或 `X-Search-Backend: database`，每次回退都记录到 `MeiliSearch` 日志频道。
- `maintenance/run.php MeiliSearch:EvaluateSearch --file=queries.tsv` 按一份查询及其应找到的页面的清单，为搜索建议、全文搜索和回车打分，用来衡量设置改动的效果。

[docs/operations.md](docs/operations.md) 讲生产环境的运行，[docs/how-it-works.md](docs/how-it-works.md) 讲索引、排序和扩展点（英文）。

## 要求

| 组件 | 支持 |
|---|---|
| MediaWiki | 1.47（LTS），在 CI 中测试 |
| PHP | 8.3 或更高，MediaWiki 1.47 的要求 |
| 读者的浏览器 | MediaWiki 1.47 支持的任何浏览器，因为扩展不添加 JavaScript 或 CSS。CI 在 Chrome 96 和 Firefox 95（Baseline 2021 中最旧的版本）以及最新的 Chrome 和 Firefox 中搜索 |
| Meilisearch | 1.56 或更高。CI 测试 1.56 和最新版本 |
| Composer | 用来安装依赖 [`overtrue/pinyin`](https://packagist.org/packages/overtrue/pinyin) 和 [`wamania/php-stemmer`](https://packagist.org/packages/wamania/php-stemmer) |
| APCu | PHP 扩展，强烈建议安装。断路器和缓存的索引状态都存在里面。没有它时，服务器卡住期间每次搜索都要等请求超时，每个请求最多 2 秒 |
| 任务队列 | MediaWiki 的任务队列运行 Sync，以及页面移动、上传和重定向变化后的索引更新。它默认在每次页面访问后运行一个任务，所以不需要额外设置 |
| 定时任务，可选 | cron、systemd timer 或类似工具，每隔几分钟运行一次 Sync 脚本。页面超过 10,000 个的 wiki 建议使用 |

wiki 的 Web 服务器和运行维护脚本的主机要能通过 HTTP 访问 Meilisearch。浏览器从不直接访问 Meilisearch。

## 安装

1. 运行带主密钥的 Meilisearch。以 Docker 为例：

   ```sh
   docker run -d --name meilisearch --restart unless-stopped \
     -p 127.0.0.1:7700:7700 -v meili_data:/meili_data \
     -e MEILI_ENV=production -e MEILI_MASTER_KEY="$MEILI_MASTER_KEY" \
     getmeili/meilisearch:v1.56
   ```

   其他运行方式也可以，见 [Meilisearch 文档](https://www.meilisearch.com/docs)。

2. 为 wiki 创建一个只能做扩展所需操作的密钥，这样主密钥不必写进 `LocalSettings.php`：

   ```sh
   curl -X POST 'http://127.0.0.1:7700/keys' \
     -H "Authorization: Bearer $MEILI_MASTER_KEY" -H 'Content-Type: application/json' \
     --data-binary '{
       "description": "MediaWiki",
       "actions": ["search", "documents.add", "documents.get", "documents.delete",
         "indexes.create", "indexes.get", "indexes.delete", "indexes.swap", "indexes.compact",
         "settings.update", "tasks.get", "stats.get", "version"],
       "indexes": ["*"],
       "expiresAt": null
     }'
   ```

   响应中的 `key` 字段就是 wiki 用的密钥。这个密钥必须覆盖所有索引（`["*"]`），因为只限部分索引的密钥在 Meilisearch 里读不到服务器版本，也看不到交换索引的任务。端到端测试用的正是这个密钥。

3. 把扩展放到 `extensions/MeiliSearch` 并安装依赖：

   ```sh
   cd extensions
   git clone https://github.com/Laoweek/mediawiki-extensions-MeiliSearch.git MeiliSearch
   cd MeiliSearch && composer install --no-dev
   ```

   如果 wiki 通过 `composer.local.json` 合并扩展的依赖（见 mediawiki.org 上的 [Composer](https://www.mediawiki.org/wiki/Composer)），改为在 MediaWiki 目录运行 `composer update --no-dev`。

4. 在 `LocalSettings.php` 中加入：

   ```php
   wfLoadExtension( 'MeiliSearch' );
   $wgSearchType = MediaWiki\Extension\MeiliSearch\MeiliSearchEngine::class;
   $wgMeiliSearchUrl = 'http://127.0.0.1:7700';
   $wgMeiliSearchApiKey = '第 2 步得到的密钥';
   ```

   像对待 `$wgSecretKey` 一样，不要让这个密钥出现在任何公开的地方。如果改为从环境变量读取，要确保 Web 服务器（PHP-FPM 默认清空环境变量）和维护脚本（包括 cron 运行的维护脚本）都设置了这个变量。

5. 构建索引。第一次搜索或编辑会加入一个 Sync 任务，之后任务队列会把索引建好。想看看效果或立即构建时，手动运行 Sync 脚本：

   ```sh
   php maintenance/run.php MeiliSearch:Sync
   ```

6. 可选：用 cron 运行 Sync 脚本。页面超过 10,000 个的 wiki，以及任务队列本来就只由 cron 运行（`$wgJobRunRate = 0`）的 wiki 建议这样做。把它加入运行维护脚本的用户的 crontab：

   ```
   */5 * * * * php /path/to/mediawiki/maintenance/run.php MeiliSearch:Sync
   ```

第一次构建完成之前，搜索使用数据库搜索，`$wgMeiliSearchFallback` 关闭时则提示搜索暂时不可用。`Special:SearchStatus` 显示进度。大型 wiki 的第一次构建需要运行好几次。[docs/operations.md](docs/operations.md#sync) 说明任务和 cron 如何分担工作（英文）。

## 设置

| 设置 | 默认值 | 用途 |
|---|---|---|
| `$wgMeiliSearchUrl` | `http://meilisearch:7700` | 服务器地址 |
| `$wgMeiliSearchApiKey` | `null` | wiki 服务器搜索和写入时用的密钥，不会发给浏览器。服务器没有主密钥时为 `null` |
| `$wgMeiliSearchIndexPrefix` | `$wgDBname`，设置了 `$wgDBprefix` 时后接 `_` 和 `$wgDBprefix` | 本 wiki 索引名的前缀，让多个 wiki 共用一台服务器。ASCII 字母、数字、`_` 和 `-` 以外的字符变成 `_` |
| `$wgMeiliSearchExcludeSelectors` | `[]` | 额外不进索引的元素，例如 `[ '.navbox' ]`。支持标签名、类、ID、`div.navbox` 这样的组合，以及用空格分隔的后代选择。遇到其他选择器时，Sync 报错并指出是哪一个 |
| `$wgMeiliSearchCategoryRanks` | `[]` | 分类名（不带名字空间）到排名的映射，取值 0 到 9。页面取其分类中的最高排名，没有匹配的分类时为 1，消歧义页（Disambiguator 的 `__DISAMBIG__`）为 0 |
| `$wgMeiliSearchDescriptionProperty` | `null` | 没有其他扩展提供描述时，在搜索建议和 REST 结果中作为页面描述显示的页面属性，例如 `description` |
| `$wgMeiliSearchSettings` | `[]` | 页面索引的 Meilisearch 设置，例如 `synonyms` 或 `stopWords`。每个顶层键整体替换计算所得的同名值。提供摘要的章节索引保持计算所得的设置 |
| `$wgMeiliSearchStemming` | `true` | 在全文搜索中，也找出名称中含查询词其他词形的页面，例如 `overdosing` 找到 "Overdose"。适用于加泰罗尼亚语、丹麦语、荷兰语、英语、芬兰语、法语、德语、意大利语、挪威语、葡萄牙语、罗马尼亚语、俄语、西班牙语和瑞典语。通过其他词形的命中，按原样词语同等命中的 70% 计 |
| `$wgMeiliSearchFallback` | `true` | 保持数据库搜索索引为最新，并在 Meilisearch 不可用时使用它 |
| `$wgMeiliSearchRecordMisses` | `true` | 记录无结果的搜索，供 `Special:SearchMisses` 使用 |
| `$wgMeiliSearchSyncJobs` | `true` | Sync 有工作时从任务队列运行它，这样 wiki 不需要 cron 条目。搜索、编辑和状态页在每台 Web 服务器上最多每 10 秒检查一次是否有工作。设为 `false` 则只由 cron 运行 Sync |

修改影响索引的设置（`ExcludeSelectors`、`CategoryRanks`、`Settings`、`Stemming` 或内容语言）后，下一次 Sync 会在后台构建新索引，完成后换上。索引的其他输入变化时也是这样，例如 `MediaWiki:Search-ignored-headings` 或新的 MediaWiki 版本（见 [docs/operations.md](docs/operations.md#when-a-full-build-starts)，英文）。在此之前搜索继续使用旧索引。

一个有导航框、分类排名和同义词的 wiki 的示例：

```php
$wgMeiliSearchExcludeSelectors = [ '.navbox' ];
$wgMeiliSearchCategoryRanks = [ '特色条目' => 5, '小作品' => 0 ];
$wgMeiliSearchSettings = [ 'synonyms' => [ '单车' => [ '自行车' ], '自行车' => [ '单车' ] ] ];
```

## 语言

内容语言决定 Meilisearch 的 locale，所以中文、日文、韩文和泰文能正确分词，短字符串也不会被误判成别的语言。名称以语言族的所有变体建立索引（例如所有中文字形变体，`zh-cn` wiki 也一样），含汉字、假名或谚文的名称还会逐字索引，所以名称的任何一部分都能找到页面。中文 wiki 的每个名称都有拼音和拼音首字母。其他扩展可以通过 `MeiliSearchNameVariants` 钩子添加名称的其他形式，例如罗马字（见 [docs/how-it-works.md](docs/how-it-works.md)）。在全文搜索中，`wamania/php-stemmer` 支持的 14 种语言的 wiki 还能按词语的其他词形找到名称（`$wgMeiliSearchStemming`）。

界面消息有英文和简体中文。

## 限制

- 搜索语法一节列出的关键字以外的关键字，例如 `insource:`、`morelike:` 或 `deepcat:`，按普通词语搜索。不支持正则表达式搜索。
- 每个关键字只取一个值。用 `|` 分隔的多个值，例如 CirrusSearch 的 `incategory:A|B`，不会匹配任何页面。
- `intitle:` 让整个查询只搜索页面名称，而不像 CirrusSearch 那样只限定它自己的值。`prefix:` 必须放在最后。
- Special:Search 每个查询最多翻到 1,000 条结果。
- 每个 wiki 只搜索自己的页面，不支持跨 wiki 搜索。

## 更新

拉取最新的 `main`，在扩展目录（使用合并插件时在 MediaWiki 目录）运行 `composer update --no-dev`，Sync 照常从任务队列或 cron 运行。更新改变了索引内容时，Sync 会在后台重建索引并换上，不需要其他操作。没有版本号和发布：wiki 运行最新的 `main`，那里的每个提交都通过了 CI。

卸载时，删除 `wfLoadExtension` 和 `$wgSearchType` 两行以及添加过的 cron 条目，再从 Meilisearch 删除本 wiki 的索引：`<前缀>_pages`、`<前缀>_sections`、`<前缀>_meta` 和 `<前缀>_misses`，以及存在时的 `<前缀>_pages_next` 和 `<前缀>_sections_next`。同一台服务器上其他 wiki 的前缀可能以相同的字符开头，所以要按这些名字精确删除。如果 `$wgMeiliSearchFallback` 是关闭的，之后运行 `php maintenance/run.php rebuildtextindex`，因为数据库搜索索引没有保持更新。

## 参与贡献

最有用的错误报告包含搜索的文字、期望的结果和 `MeiliSearch:Sync --status` 的输出。[CONTRIBUTING.md](CONTRIBUTING.md) 说明代码结构和检查，[SECURITY.md](SECURITY.md) 说明如何报告安全漏洞（均为英文）。

## 许可证

MIT，见 [LICENSE](LICENSE)。例外是基准测试的查询集 `dev/bench/queries/` 和 `dev/corpus/simplewiki/include.txt`：其中的维基百科文字采用 CC BY-SA 4.0，DBpedia-Entity 数据采用 MIT，见 [dev/bench/queries/LICENSE.md](dev/bench/queries/LICENSE.md)。本扩展与 Meilisearch 和维基媒体基金会均无关联。
