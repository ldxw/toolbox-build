# toolbox-build

用于构建官方 [在线工具箱](https://github.com/netcccyun/toolbox) Docker 镜像的仓库。

每个上游版本对应一个 `build-<版本>` 分支存放该版本的完整源码，通过 GitHub Actions 手动触发构建多架构镜像。

## 工作流

`.github/workflows/build.yml`，在 Actions 页面选择 **Build Toolbox Image** → **Run workflow**。

输入参数：

| 参数 | 说明 |
| --- | --- |
| 版本号（`version`） | 留空则自动取官方仓库 `netcccyun/toolbox` 最新 tag；可填 `1.12`、`v1.12` 或 `1.12.0` |
| 强制覆盖（`force`） | 不勾：`build-<版本>` 分支已存在时直接复用该分支构建；勾选：重新拉取官方该版本源码并强制重建分支 |
| 使用官方 main 分支最新代码（`use_main`） | 不勾（默认）：按版本号/tag 构建；勾选：忽略版本号，分支固定为 `build-main`，拉取官方 `main` 最新代码，镜像版本号取源码 `config/app.php` 中的 `version` |
| 使用自己修复的分支 fix（`use_fix`） | 不勾（默认）：按上述规则构建；勾选：忽略版本号与 `use_main`，直接构建仓库里 `fix` 分支当前内容，只推送 `fix` 与 `fix-<UTC时间戳>` 两个标签（不覆盖 `latest` 与 `v<版本号>`） |
| 同时推送到阿里云 ACR（`aliyun`） | 不勾（默认）：只推 ghcr；勾选：额外推送一份到阿里云 ACR |

## 分支存放方式

- 分支名：`build-<上游 tag>`，例如 `build-1.12.0`；勾选 `use_main` 时为固定分支 `build-main`。
- 自己修复功能用 `fix` 分支：从 `build-main` 拉出，勾选 `use_fix` 时直接构建该分支当前内容（工作流不会覆盖或重建它，改完 `fix` 分支重新触发即可）。
- 分支内容：官方仓库 `netcccyun/toolbox` 该 tag 的完整源码，含官方的 `.github/docker/` 构建文件。
- 创建/重建分支时会把官方 `.github/docker/Dockerfile` 的源码获取方式从 `wget main.zip` 改为 `COPY . /usr/src/www`，保证镜像用的是该 tag 的源码而不是 main；对应的 `COPY config/`、`COPY entrypoint.sh` 路径也改为 `.github/docker/` 下。
- 构建直接使用分支里的 `.github/docker/Dockerfile`，构建上下文为分支根目录。
- 分支不存在或勾选强制覆盖时，会自动拉取官方源码并创建/重建分支；否则复用已有分支。

## 镜像

默认推送到 GitHub Container Registry：`ghcr.io/<owner>/<repo>`（仓库名转小写，即 `ghcr.io/ldxw/toolbox-build`）。

勾选「同时推送到阿里云 ACR」时，额外推送到 `<ALIYUN_REGISTRY>/<ALIYUN_REPOSITORY>`。

标签：

- `latest`
- `v<版本号>`，例如 `v1.12.0`
- 勾选 `use_fix` 时只推 `fix` 与 `fix-<UTC时间戳>`（如 `fix-20261216-073000`）

支持 `linux/amd64` 与 `linux/arm64`。

## 前置设置

- Settings → Actions → General：Workflow permissions 设为 **Read and write**（工作流需要推送分支），或配置可写 packages 的 PAT（secret `GHCR_TOKEN`）。
- 首次推送后，在仓库 Packages 页面把镜像可见性改为 Public。
- 推阿里云 ACR 时需配置 secrets：`ALIYUN_REGISTRY`（如 `registry.cn-hangzhou.aliyuncs.com`）、`ALIYUN_USERNAME`、`ALIYUN_PASSWORD`、`ALIYUN_REPOSITORY`（如 `ldxw/toolbox-build`）。
