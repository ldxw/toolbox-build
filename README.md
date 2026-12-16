# 工具箱插件仓库（plugin 分支）

在线工具箱的插件分发仓库，集中存放定制插件源码与安装包，面向多插件扩展。收录清单见下方表格。

## 插件清单与介绍

| 插件 | 名称 | 功能 | 源码 | 安装包 |
| --- | --- | --- | --- | --- |
| douyintool | 抖音快手工具箱 | 解析、热门、用户、直播 | `plugin/utility/douyintool/` | `dist/douyintool.zip` |

### douyintool（抖音快手工具箱）

源码 `plugin/utility/douyintool/`，安装包 `dist/douyintool.zip`。基于 douyin-tool-cloudflare 全站功能移植，前端重写为工具站风格（Vue2），提供解析、热门、用户、直播四类功能。解析 / 用户 / 直播三个 Tab 内置示例，点击即可填入并请求。接口清单与技术说明见[插件文档](plugin/utility/douyintool/README.md)。

## 安装与数据库

工具站原生安装插件就是往 `toolbox_plugin` 表插一条记录，下面把安装、写库、报错处理放在一起。

### 后台安装

后台「插件管理」上传 `dist/` 下的 zip 即可。安装器流程：解压 → 校验目录 → 移到 `plugin/<域>/<插件名>/` → 执行 `Install.php` → 写入 `toolbox_plugin` 表。同名插件走更新，`alias` 不变。

### 手动写库

不走后台时可直接 INSERT，以 douyintool 为例（值与 `Install.php` 一致）：

```sql
INSERT INTO `toolbox_plugin`
  (`alias`, `title`, `class`, `keyword`, `weight`, `enable`, `level`, `login`, `request_count`, `category_id`, `desc`, `create_time`, `update_time`)
VALUES
  ('douyintool', '抖音快手工具箱', 'utility\\douyintool', 'douyintool,douyinkuaishou', 0, 1, 0, 0, 0, 3, '抖音/快手解析、评论、用户、直播、热榜全功能工具（游客态）', NOW(), NOW());
```

`alias` 和 `class` 在表中唯一，重复会失败；`class` 对应源码目录，SQL 里写双反斜杠、入库为单反斜杠。手动写库只登记记录，源码仍须放到站点的 `plugin/utility/douyintool/`。

### 全新安装报 1364

```
SQLSTATE[HY000]: General error: 1364 Field 'create_time' doesn't have a default value
```

原因是站点 `toolbox_plugin` 表的 `create_time` / `update_time` 为 `NOT NULL` 且无默认值，安装器插入时未赋值（MySQL 严格模式触发）。覆盖更新不触发，只需修全新安装场景。

在站点数据库执行，给两个字段补默认值（MariaDB 10.6 / MySQL 5.6+ 适用）：

```sql
ALTER TABLE `toolbox_plugin`
  MODIFY COLUMN `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP,
  MODIFY COLUMN `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP;
```

容器内通常没有 mysql 客户端，可在站点容器里执行这条，自动读 `/app/www/.env` 的连接参数：

```bash
php -r '$e=parse_ini_file("/app/www/.env",true)["DATABASE"];$t=($e["PREFIX"]??"toolbox_")."plugin";$p=new PDO("mysql:host={$e["HOSTNAME"]};dbname={$e["DATABASE"]}".(!empty($e["HOSTPORT"])?";port={$e["HOSTPORT"]}":""),$e["USERNAME"],$e["PASSWORD"]);$p->exec("ALTER TABLE `$t` MODIFY COLUMN `create_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP, MODIFY COLUMN `update_time` datetime NOT NULL DEFAULT CURRENT_TIMESTAMP ON UPDATE CURRENT_TIMESTAMP");echo "OK: $t\n";'
```

输出 `OK: toolbox_plugin` 即可，回去重新上传 zip 安装。全新部署的站点应导入带默认值定义的 `install.sql`。

> 本仓库只存放插件，不含站点代码与 `install.sql`；上述表结构修复需在站点侧执行。

## 插件结构与打包

每个插件由源码目录和安装包组成，命名保持一致：

- 源码：`plugin/<域>/<插件名>/`，域按类型分为 `utility` / `dev` / `web` / `fun` 等。
- 安装包：`dist/<插件名>.zip`，zip 内路径前缀为 `<域>/<插件名>/...`，根目录含 `Install.php`。

`Install.php` 定义 `plugin\<域>\<插件名>\Install` 类，`Install()` 返回 `title` / `alias` / `class` / `desc` 供安装器写库，`UnInstall()` 是卸载回调。新增插件按此结构放源码、把 zip 打到 `dist/`，再到「插件清单与介绍」补一行。

源码改动后重打 zip 前先做语法检查：

```bash
for f in $(find plugin/<域>/<插件名> -name '*.php'); do php -l "$f" || exit 1; done
unzip -t dist/<插件名>.zip
```
