# svtool（短视频解析工具箱）

源码目录 `plugin/utility/svtool/`，安装包 `dist/svtool.zip`。

支持抖音、快手、小红书、B站、微博、头条、皮皮虾、皮皮搞笑、最右、豆包、即梦等平台
去水印解析。解析统一转发到已部署的国内 EdgeOne 聚合 API（shortv-edge），由国内出口 IP
解析，绕开 B站/小红书等对海外 IP 的风控；媒体直链经 `/api/proxy` 代理播放/展示绕开 403 防盗链。

## 多接口配置

后台「插件管理 → svtool → 插件变量」里，**每个接口单独加两行变量**（都是纯文本，直接填，不要写 JSON）：

| 变量名 | 示例值 | 说明 |
| --- | --- | --- |
| `api1_name` | `国内主线路` | 第 1 个接口的名字，前台切换按钮上显示，留空自动显示「接口 1」 |
| `api1_base` | `https://eo.example.com` | 第 1 个接口根地址（必填） |
| `api2_name` | `备用线路` | 第 2 个接口的名字 |
| `api2_base` | `https://eo2.example.com` | 第 2 个接口根地址 |
| `api3_name` / `api3_base` | ... | 第 3 个、第 4 个……依此类推 |

接口按 `api1` → `api2` → `api3` 顺序排列，遇到空的 `_base` 即停止（编号要连续，别跳号）。
每个接口还可选配 `apiN_key` / `apiN_user_key` / `apiN_origin`（N 为接口序号），留空回退到公共的 `api_key` / `user_key` / `origin`；其中 `user_key` 再留空则回退到 `api_key`：

| 变量名 | 说明 |
| --- | --- |
| `apiN_key` | 通用鉴权头 `X-API-Key`，`/api/parse`、`/api/proxy`、`/api/health` 用；这些接口当前公开可不填 |
| `apiN_user_key` | `/api/user` 专用鉴权头 `X-API-Key`，**必须与 API 侧环境变量 `USER_API_KEY` 一致**，否则用户主页解析返回 401。该 key 按平台不同（CF / EO 海外 / EO 国内各一套），每个接口按其 `apiN_base` 指向的平台填对应 key；留空才回退到 `apiN_key` / 公共 `api_key` |
| `apiN_origin` | 该接口请求来源域名，命中 API 侧 `ALLOWED_ORIGINS` 白名单时使用。留空时插件自动用当前站点域名作 `Origin`/`Referer`；若解析报 `API HTTP 403`（接入域名不在白名单内），说明 API 侧开了白名单但不含你的站点域名，需把站点域名加进 API 侧 `ALLOWED_ORIGINS`，或在此显式填一个白名单内的域名 |

为什么 `/api/user` 要单独的 key：API 侧只有这个端点用 `USER_API_KEY` 做服务端鉴权（它能借登录 Cookie 抓任意用户主页，属敏感接口），`/api/parse` 与 `/api/proxy` 不校验。所以把 user 的 key 拆出来单独配，和通用 key 互不干扰。

**每个平台一套独立 key，不要共用**：API 侧按部署平台把 key 拆成 `CF_USER_API_KEY`（Cloudflare）、`EO_USER_API_KEY`（EdgeOne 海外）、`EO_CN_USER_API_KEY`（EdgeOne 国内）三个变量，各自注入对应平台运行时的 `USER_API_KEY`，值互不相同（部署时未填该平台变量则不启用该平台的 `/api/user`）。运行时读取名 `USER_API_KEY` 与请求头 `X-API-Key` 不变。因此插件里每个接口 `apiN_base` 指向哪个平台，就给它的 `apiN_user_key` 填那个平台的 key；即便两个接口的通用 key（`apiN_key`）相同，user key 也要各填各的，否则指向别的平台会返回 401。只有确认某两个接口确实指向同一平台、key 值相同时，才可省略让它们回退到同一个公共 `user_key`。

为什么不用 JSON：后台插件变量是单行文本框，JSON 里的双引号会破坏输入框的 `value` 属性导致存不进去，所以用扁平变量。

兼容旧配置：若一个 `apiN_base` 都没填，会依次尝试旧的 `apis`（JSON 数组）和单套 `api_base` / `api_key` / `origin`。
前台顶部「解析接口」一行会列出全部已配置接口，点按钮即可切换，选择记在浏览器
localStorage（`svtool_api`），下次进入自动恢复；未配置的接口按钮置灰不可选。

## 接口清单

| 接口 | 说明 |
| --- | --- |
| `health` | 探活，返回接口列表 `apis`、`current` 当前索引 |
| `checkPlatform` | 单接口可用性 / 风控探测（带 10 分钟缓存，按接口索引隔离） |
| `checkAll` | 一次探测全部平台状态灯（EO 仅 `/api/health`，全平台共用整体状态） |
| `parse` | POST `{text\|url, api}` → 分享链接解析 |
| `sv` | POST `{url, api}` → 聚合解析（EO 按域名自动分派，前端统一走此接口） |
| `user` | POST `{q\|url\|id, count, api}` → 用户主页资料 + 作品 |
| `comments` | POST `{url\|id, cursor, count, api}` → 抖音作品评论列表（走 EO `/api/comment`，游客态无需 key，count 1–50） |
| `replies` | POST `{url\|id, comment_id, cursor, count, api}` → 某条评论的回复（count 1–30） |
| `seedRefresh` | 游客 CK 推送落盘（兼容保留，解析本身已不走本地 CK，写 douyintool 共用文件） |

## 返回协议

统一 `{status:'ok'|'error', message, data}`。`parse`/`sv` 成功时 `data` 为 16 字段媒体 JSON，
并在 API 基础上补充：

- `url` / `cover` / `images_proxy` → 已换成 `/api/proxy` 代理地址，可直接播放 / 展示
- `url_origin` / `cover_origin` → 原始直链
- `url_download` → `download=true` 的代理地址，供前端「下载视频」按钮使用
- `_platform` → 平台 key（代理注入 Referer 用）

前端封面与图集用 `<img>` 直接渲染，不再显示 URL 文本；视频 `<video controls>` 直接播放，
下方提供下载按钮。抖音/自动识别作品解析结果下方带评论区（评论列表、点赞/IP/时间、表情图、
贴纸配图、回复展开、加载更多），走 EO `/api/comment`，游客态公开接口无需 key。

## 技术说明

- 请求参数 `api` 为接口索引数字或接口名，优先级最高；未指定时用接口列表第一项。
- 选中状态存 `EoClient` 静态字段（`apiList` / `current`），PHP 每请求独立，天然隔离，
  解析与媒体代理自动跟随同一接口。
- EO 是聚合入口，只暴露 `/api/health` 无逐平台端点，故全部平台状态灯共用同一整体状态，
  探测结果按接口索引隔离缓存、切接口即时重检，浏览器状态也按接口分别记忆。
- 站点侧仅依赖 `lib/EoClient.php` + `lib/Http.php` + `lib/Cache.php`，本地解析/签名/CK 解析器
  已从包中移除。
- API 侧：`/api/parse`、`/api/proxy`、`/api/health` 仅做 `ALLOWED_ORIGINS` 白名单校验（看 Origin/Referer），无强制鉴权；`/api/user` 额外用 `USER_API_KEY` 做服务端鉴权（请求头 `X-API-Key`），由本插件的 `apiN_user_key` / 公共 `user_key` 对接。该 key 按平台（CF / EO 海外 / EO 国内）各不相同，运行时读取名 `USER_API_KEY` 与请求头 `X-API-Key` 均不变。
- 包名占位 `EO_API_HOST` 仅作未配置提示，实际域名在后台 `apis` 填，填完即生效、无需重建包。
