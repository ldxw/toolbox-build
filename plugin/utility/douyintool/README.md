# douyintool（抖音快手工具箱）

源码目录 `plugin/utility/douyintool/`，安装包 `dist/douyintool.zip`。基于 douyin-tool-cloudflare 全站功能移植，前端重写为工具站风格（Vue2），共 16 个接口。解析 / 用户 / 直播三个 Tab 内置示例，点击即可填入并请求。

## 接口清单

| 分类 | 接口 |
| --- | --- |
| 解析 | `parse` `aweme` `videoUrl` `comments` `replies` |
| 用户 | `user` `userPosts` |
| 直播 | `live` `liveMessages` |
| 快手 | `ksPhoto` `ksUser` `ksComments` `ksReplies` |
| 热门 | `hot` `hotTopic` |

## 技术说明

- 抖音作品详情走签名接口 `aweme/detail`；图文作品只返回 `images`、不返回 `url`（避免把配乐 mp3 当视频）。
- 抖音海外 IP 下分享页 SSR 为空，不能依赖分享页取数。
- 返回协议为 `{status:'ok'|'error', message, data}`。

## 游客凭证刷新密钥

CI 铸好游客 ck 后 POST 到 `/api/douyintool/seedRefresh` 落盘。刷新接口的 token 在后台
「插件管理 → 编辑 → 插件变量」里配置，路径固定为：变量名 `seed_token`、类型「文本」、
变量值填 CI 侧 `TOOLBOX_SEED_TOKEN` 同一个值。保存后即时生效，无需改代码或重建插件包。
