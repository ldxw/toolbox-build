# douyintool 游客 ck 自动更新 —— 修改指令文档

面向对象：负责改代码的项目 AI。本文自包含，照做即可完成整套机制。

## 0. 目标与已定事实

目标：抖音游客凭证（ck）过期后，由原版 CI 每周自动铸新凭证并推送到插件站落盘，插件站运行时优先用落盘的新凭证，免得解析失效。

已确认事实（不要重新论证，直接采用）：

- ck 包括 `ttwid` / `UIFID_TEMP`(uifid) / `s_v_web_id`(svwebid) / `webid` / `__ac_nonce` / `__ac_signature`。是抖音 Set-Cookie 下发的匿名会话凭证，有效期约一年，**没有刷新 API**，只能用干净浏览器访问重新获取。
- 原版是 Cloudflare Workers，无状态、无文件系统、起不了 chromium。铸 ck 的脚本只能跑在 GitHub Actions，不在 Workers 运行时。
- 原版 `/tmp/dycf/.github/workflows/refresh-seeds.yml` 已实现定时铸 ck：cron `0 4 * * 1`（周一北京 12:00）+ workflow_dispatch；`npm ci` → playwright 装 chromium → `npm run seed`（失败重试 3 次，全失败开 issue 保留旧 ck）→ 写回 `src/seeds.js` → git commit/push → `npx wrangler deploy`。
- 插件站是 ThinkPHP 8 + Alpine/php83 纯 PHP 镜像，无 node/chromium，`runtime/` 目录可写，用来持久化落盘凭证。

## 1. 涉及的两个仓库

| 仓库 | 路径 | 分支 / HEAD | 本任务改什么 |
| --- | --- | --- | --- |
| 原版 | `/tmp/dycf` | main | `scripts/mint-seeds.mjs` 末尾加 POST；`.github/workflows/refresh-seeds.yml` 注入两个 env |
| 插件仓 | `/data/php/github/toolbox-build` | `plugin` / `1c87ecf` | `lib/Seeds.php`、`App.php` 加落盘读取与接收接口；重打 `dist/douyintool.zip` |

插件仓是纯插件分发仓，只有 `README.md`、`plugin/utility/douyintool/`、`dist/douyintool.zip`。不要往里恢复站点核心代码。

重要：下述 A/C/D 三处改动可能已存在于当前工作区（上一个会话已改好并校验过）。**先 Read 核对现状，已含目标代码就跳过，不要重复添加。** B 处 workflow 与站点配置则尚未做。

---

## 2. 逐处改动

### A. `/tmp/dycf/scripts/mint-seeds.mjs`

在文件末尾（写回 seeds.js 的 `await fs.writeFile(OUT, content, 'utf8');` 与两行 console.log 之后）追加以下整段。作用：配了 `SEED_POST_URL` 才推送；失败只告警，不影响原版主流程。

```js
// 顺手把新铸的 ck 推送给工具站插件（可选，配了 SEED_POST_URL 才发）。
// 推送失败只告警，不影响原版「写 seeds.js + wrangler deploy」的主流程。
const postUrl = (process.env.SEED_POST_URL || '').trim();
if (postUrl) {
  const url = `${postUrl.replace(/\/+$/, '')}/api/douyintool/seedRefresh`;
  const payload = { token: process.env.SEED_TOKEN || '', seeds, hot_ac: hotAc };
  try {
    const res = await fetch(url, {
      method: 'POST',
      headers: { 'content-type': 'application/json', 'user-agent': UA },
      body: JSON.stringify(payload),
      signal: AbortSignal.timeout(15000),
    });
    const text = await res.text();
    console.log(`seedRefresh ${res.status}: ${text.slice(0, 200)}`);
    if (!res.ok) console.warn('插件站 seedRefresh 返回非 2xx，请检查 SEED_TOKEN / 路径');
  } catch (err) {
    console.warn(`推送插件站失败: ${err.message}（不影响原版 seeds.js）`);
  }
}
```

注意字段名是 `hot_ac`（不是 `hotAc`），必须与接口侧一致。

### B. `/tmp/dycf/.github/workflows/refresh-seeds.yml`

在 `Mint fresh guest cookies (retry up to 3 times)` 步骤的 `env:` 块里，现有 `SEED_COUNT: 3` 下面加两行：

```yaml
        env:
          SEED_COUNT: 3
          SEED_POST_URL: ${{ vars.SEED_POST_URL }}
          SEED_TOKEN: ${{ secrets.SEED_TOKEN }}
```

说明：

- `SEED_POST_URL` 用仓库 Variables（非敏感），填插件站根 URL，脚本会自动拼 `/api/douyintool/seedRefresh`。若站点有入口文件或伪静态前缀，把 base 调到拼接后正好命中接口为止。
- `SEED_TOKEN` 用仓库 Secrets（敏感），值必须与插件站配置 `douyintool_seed_token` 完全一致。
- 不配这两个值时脚本不 POST，原版行为完全不变，所以这一步对原版是安全的。
- mint 步骤有 3 次重试循环，只有成功铸出 seed 的那次才会走到 POST，不会重复推送废数据。

其余步骤（commit、deploy、开 issue）一律不动。

### C. `plugin/utility/douyintool/lib/Seeds.php`

1）在类里加两个静态属性：

```php
    /** runtime 覆盖文件：原版 CI 铸好 ck 后 POST 给 seedRefresh 写入这里 */
    private static $RUNTIME_FILE = null;
    /** null=尚未探测；数组=已加载（可能为空表示用内置） */
    private static $runtime = null;
```

2）加 `load()` 方法（优先读 runtime 文件，逐项校验，静态缓存，异常静默回退内置）：

```php
    private static function load(): array
    {
        if (self::$runtime !== null) return self::$runtime;
        $seeds = self::$SEEDS;
        try {
            if (self::$RUNTIME_FILE === null) {
                self::$RUNTIME_FILE = app()->getRootPath() . 'runtime/douyintool_seeds.json';
            }
            $file = self::$RUNTIME_FILE;
            if (is_file($file)) {
                $data = json_decode((string)file_get_contents($file), true);
                if (!empty($data['seeds']) && is_array($data['seeds'])) {
                    $valid = [];
                    foreach ($data['seeds'] as $s) {
                        if (!empty($s['ttwid']) && !empty($s['uifid'])) $valid[] = $s;
                    }
                    if ($valid) $seeds = $valid;
                }
            }
        } catch (\Throwable $e) {
            // runtime 不可读时静默回退内置凭证
        }
        self::$runtime = $seeds;
        return $seeds;
    }
```

3）`all()` 与 `get()` 改为走 `self::load()`：

```php
    public static function all(): array
    {
        return self::load();
    }

    public static function get(int $index): array
    {
        $seeds = self::load();
        $n = count($seeds);
        return $seeds[($index % $n + $n) % $n];
    }
```

4）`hotAc()` 改为优先读文件里的 `hot_ac`，失败回退内置 `$HOT_AC`：

```php
    public static function hotAc(): array
    {
        try {
            if (self::$RUNTIME_FILE === null) {
                self::$RUNTIME_FILE = app()->getRootPath() . 'runtime/douyintool_seeds.json';
            }
            if (is_file(self::$RUNTIME_FILE)) {
                $data = json_decode((string)file_get_contents(self::$RUNTIME_FILE), true);
                if (!empty($data['hot_ac']['nonce']) && !empty($data['hot_ac']['signature'])) {
                    return $data['hot_ac'];
                }
            }
        } catch (\Throwable $e) {
            // 回退内置
        }
        return self::$HOT_AC;
    }
```

方法签名均未变，Douyin.php / Base.php 等调用方无需改动。

### D. `plugin/utility/douyintool/App.php`

在 `health()` 方法之后新增第 17 个 public 方法 `seedRefresh()`（原 16 个对外 API 之外的新增接口）：

```php
    /**
     * POST /api/seedRefresh —— 原版 CI 铸好 ck 后推送到此处落盘。
     * body: {token, seeds:[{ttwid,uifid,...}], hot_ac:{nonce,signature,created}}
     * token 来自 config_get('douyintool_seed_token')，未配置则拒绝任何推送。
     */
    public function seedRefresh()
    {
        $expected = (string)config_get('douyintool_seed_token', '');
        if ($expected === '') return $this->fail('未配置 seed token，刷新接口已关闭');

        $p = request()->param();
        $token = (string)($p['token'] ?? '');
        if ($token === '' || !hash_equals($expected, $token)) return $this->fail('token 不正确');

        $seeds = $p['seeds'] ?? null;
        if (!is_array($seeds) || !$seeds) return $this->fail('seeds 不能为空');
        $valid = [];
        foreach ($seeds as $s) {
            if (!is_array($s)) continue;
            if (empty($s['ttwid']) || empty($s['uifid'])) continue;
            $valid[] = [
                'id'       => (string)($s['id'] ?? ('seed' . count($valid))),
                'ttwid'    => (string)$s['ttwid'],
                'uifid'    => (string)$s['uifid'],
                'svwebid'  => (string)($s['svwebid'] ?? 'verify_'),
                'webid'    => (string)($s['webid'] ?? ''),
                'created'  => (int)($s['created'] ?? time()),
            ];
        }
        if (!$valid) return $this->fail('seeds 中没有可用的 ttwid/uifid');

        $hotAc = $p['hot_ac'] ?? null;
        $hot = null;
        if (is_array($hotAc) && !empty($hotAc['nonce']) && !empty($hotAc['signature'])) {
            $hot = [
                'nonce'     => (string)$hotAc['nonce'],
                'signature' => (string)$hotAc['signature'],
                'created'   => (int)($hotAc['created'] ?? time()),
            ];
        }

        $payload = [
            'seeds'   => $valid,
            'hot_ac'  => $hot,
            'updated' => time(),
        ];
        try {
            $dir = app()->getRootPath() . 'runtime';
            if (!is_dir($dir)) @mkdir($dir, 0755, true);
            $file = $dir . DIRECTORY_SEPARATOR . 'douyintool_seeds.json';
            $tmp = $file . '.tmp';
            file_put_contents($tmp, json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT), LOCK_EX);
            rename($tmp, $file);
            return $this->ok(['count' => count($valid), 'updated' => $payload['updated']]);
        } catch (Throwable $e) {
            return $this->err($e);
        }
    }
```

要点：token 用 `hash_equals` 校验；seeds 逐项校验 ttwid/uifid 后白名单重建；原子写（先 .tmp 再 rename）；返回协议是站点原生 `{status,message,data}`，不是 code/msg/data。

### E. 插件站配置

在站点配置表新增变量 `douyintool_seed_token`，值与 CI Secrets 里的 `SEED_TOKEN` 完全一致。未配置时 `seedRefresh()` 会拒绝所有推送（返回「未配置 seed token，刷新接口已关闭」）。

注意拼写：是 `douyintool_seed_token`，不是 `douyintool-seed-token` 也不是别的。

---

## 3. 打包

改完 C/D 后重打 `dist/douyintool.zip`。本机 PHP 8.3 无 ZipArchive、无 vendor，跑不了 `think plugin:package`，只能用 Python zipfile。

包结构要求：14 个文件，路径前缀 `utility/douyintool/`，根目录含 `Install.php`，**排除 README.md**（与原包结构一致，别多打）。

```python
import os, zipfile
plugin_dir = '/data/php/github/toolbox-build/plugin/utility/douyintool'
base_dir   = '/data/php/github/toolbox-build/plugin'   # 基准：让 relpath 得到 utility/douyintool/...
out        = '/data/php/github/toolbox-build/dist/douyintool.zip'
with zipfile.ZipFile(out, 'w', zipfile.ZIP_DEFLATED, compresslevel=9) as z:
    for root, dirs, files in os.walk(plugin_dir):
        for f in sorted(files):
            if f == 'README.md':
                continue
            full = os.path.join(root, f)
            z.write(full, os.path.relpath(full, base_dir))
```

预期结果约 63539 字节 / 14 文件（字节数会随内容微调，以实际为准，重点是文件数与结构）。

---

## 4. 校验（本机做，别省）

```bash
# PHP 语法：13 个文件全部通过
find /data/php/github/toolbox-build/plugin/utility/douyintool -name '*.php' \
  -exec /usr/bin/php8.3 -l {} \;

# mint 脚本语法：本机 node 是 bun shim，不能用 node --check（会执行脚本触发 playwright）
# 用 acorn 纯解析：
node -e "const a=require('/data/php/notepad/frontend/node_modules/acorn');a.parse(require('fs').readFileSync('/tmp/dycf/scripts/mint-seeds.mjs','utf8'),{ecmaVersion:'latest',sourceType:'module'});console.log('mint 脚本语法 OK (acorn)')"

# zip 完整性
unzip -t /data/php/github/toolbox-build/dist/douyintool.zip

# 包内确认新方法存在
unzip -p dist/douyintool.zip utility/douyintool/App.php | grep -c seedRefresh
unzip -p dist/douyintool.zip utility/douyintool/lib/Seeds.php | grep -c 'function load'
```

全部通过才算改完。真实站点的运行时 e2e（POST 推送 → 落盘 → 插件读新凭证）按项目规则放远程沙箱（ssh 测试机 / ibx role test），不在本机跑浏览器。

---

## 5. 约束与勿做

- **不要自作主张 commit / push**。只有用户明确说"提交/推送"才执行；改完先停下汇报。
- 若用户要求提交：Conventional Commits（`type(scope): 中文摘要`，≤72 字符、结尾不加句号）；HTTPS 无凭据，走 SSH key `/data/php/.ssh/id_ed25519_ldxw`。`/tmp/dycf` 与 `toolbox-build` 是两个仓库，分别提交。
- 测试一律放远程沙箱，不在本机跑服务 / 浏览器 / e2e。
- 不要捡回已完成的历史任务（TP 模板 `{url:` 白屏修复、header 间距修复都在工作区，别误回滚）。
- 本任务不涉及更新插件 README 的接口表格（seedRefresh 是内部接收接口，不是对外功能 API）；如要文档化，在 `plugin/utility/douyintool/README.md` 单列说明。
- 会话独立性：不要主动沿用其他会话的进度或待办，以本文件和当前工作区实际状态为准。
