# V免签（vmqphp）PHP 8.5 适配 · 宝塔极简部署指南

> 框架：ThinkPHP 5.1.35 LTS　|　适配目标：PHP 8.5　|　环境：宝塔面板（PHP、数据库由你在宝塔自行安装）
> 首次打开网页会自动进入**安装向导**：填数据库和基础参数即可，自动建表；老版本数据库可直接迁移，原有订单、账号、配置全部保留。
> 实测：后台登录、下单、二维码、异步回调链路通过，接口 5xx = 0，无 Deprecated / Warning / Fatal。

---

## 一、部署流程（宝塔，五步）

### 第 1 步：宝塔安装软件

在宝塔「软件商店」安装：

- **Nginx**（任意稳定版本）
- **PHP 8.5**：安装后进入 PHP 设置 → 安装扩展，确保开启
  `mysqli、pdo_mysql、gd、curl、mbstring、bcmath、intl、zip、xml`
- **MySQL / MariaDB**（5.7 或 10.6 均可）

### 第 2 步：新建站点

宝塔「网站 → 添加站点」：

- 域名：填你的域名或 IP
- **PHP 版本：选择 8.5**
- 数据库：可先不创建（向导能自动建库），也可手动建一个名为 `vmq` 的空库
- 站点根目录：默认 `/www/wwwroot/你的域名`

### 第 3 步：上传代码

把本项目全部文件上传到站点目录。**注意运行目录要指向 `public`**：

- 宝塔站点设置 →「网站目录」→ **运行目录选择 `/public`** → 保存。
- 伪静态：站点设置 →「伪静态」填入：

```nginx
location / {
    try_files $uri $uri/ /index.php?s=$uri&$args;
}
```

- 默认文档：站点设置 →「默认文档」，把 **`index.html` 放到第一行**，`index.php` 放在其后保存。
  - 本程序的登录首页是静态页 `index.html`；`index.php` 只负责后台/下单等接口路由，不要把 `index.php` 提到 `index.html` 前面。

### 第 4 步：目录权限

确保以下目录对运行用户可写（宝塔一般已自动处理，若报错手动给 775/777）：

```bash
# 在宝塔终端执行，路径换成你的站点目录
cd /www/wwwroot/你的域名
chmod -R 777 runtime public/runtime public/log config
```

> `config` 需要可写，向导要往里写数据库配置和安装标记。

### 第 5 步：打开安装向导

浏览器访问：

```
http://你的域名/install.php
```

> 若访问站点首页未自动跳转，手动打开上面的 `install.php` 即可。向导会先做环境检测，通过后再填参数。

---

## 二、向导两种安装方式

打开向导后，先选安装方式：

### A. 全新安装（空库 / 第一次部署）

填写：

| 分组 | 字段 | 说明 |
| --- | --- | --- |
| 数据库 | 地址 | 默认 `127.0.0.1` |
| 数据库 | 端口 | 默认 `3306` |
| 数据库 | 库名 | 默认 `vmq`，不存在会自动创建 |
| 数据库 | 用户名 / 密码 | 宝塔数据库账号，常见 `root` 或站点专属账号 |
| 管理员 | 后台账号 | 默认 `admin`，可改 |
| 管理员 | 后台密码 | 默认 `admin`，**请改成自己的密码** |
| 基础参数 | notifyUrl | 异步通知地址，可留空，进后台再填 |
| 基础参数 | returnUrl | 同步跳转地址，可留空 |
| 基础参数 | 订单超时关闭（分钟） | 默认 `5` |
| 基础参数 | payQf | `1` 金额上浮匹配 / `2` 下浮匹配 |

向导自动完成：连接数据库 → 创建 4 张表 → 写入管理员账号和随机密钥 `key` → 生成数据库配置 → 写入安装标记。

### B. 迁移旧版本数据库（老站点搬过来）

1. 先在宝塔「数据库」里把旧版本 V免签 的库 **导入/还原** 到当前 MySQL（库名随意，向导里填对应库名即可）。
2. 向导选择 **「迁移旧版本数据库」**，只填数据库地址、端口、库名、用户名、密码。
3. 向导只做连接校验：**不建表、不删除、不覆盖任何旧数据**；旧库里已有的账号、密码、密钥、收款码、订单原样保留；仅对旧库缺失的个别默认参数补缺。
4. 完成后用**旧版本原来的后台账号密码**直接登录即可，历史订单在后台列表照常显示。

> 兼容说明：本程序 4 张表结构与旧版本完全一致，未改字段，因此旧库可直接套用。

---

## 三、安装后核对清单

| 检查项 | 预期 |
| --- | --- |
| 向导完成页 | 提示「安装完成」，可点「进入系统」 |
| 后台登录 | 全新安装用向导填写的账号；迁移沿用旧库账号 |
| 菜单 / 统计 / 设置 / 二维码 / 订单 | 接口均正常返回 |
| 创建订单 | 下单落库 `state=0`，返回 orderId 与收款码 |
| 二维码 | 生成有效 PNG 图片 |
| 异步回调 | 监控端推送后订单置 `state=1`，notifyUrl 收到带签名参数的请求 |
| 错误码 | 无 HTTP 5xx，日志无 Fatal / Deprecated |

### 命令行自测（可选，在服务器终端执行）

```bash
B=http://127.0.0.1:80   # 换成你的站点地址

# 登录（全新安装密码以向导填写为准）
curl -c cookie.txt "$B/login?user=admin&pass=你的密码"

# 读密钥
curl -b cookie.txt "$B/admin/index/getSettings"

# 监控端心跳上线
KEY=上一步读到的key
T=$(php -r 'echo time();')
curl "$B/appHeart?t=$T&sign=$(php -r "echo md5('$T$KEY');")"
```

---

## 四、常见问题

- **打开提示环境不通过**：按向导列出的项，在宝塔 PHP 设置里开启对应扩展，或检查 `config`、`runtime` 目录权限后刷新。
- **数据库连接失败**：核对库名、账号、密码、端口；宝塔站点数据库账号需有该库权限。
- **打开提示「检测到默认文档未设定成 index.html」**：这是程序自带的纠错提示页，说明请求被 PHP 入口根页面接管了，而不是静态登录页。按上面第 3 步把 **`index.html` 设为默认文档第一行**；不要直接用 `http://域名/index.php` 当首页访问，正常入口是 `http://域名/`（即 `index.html`）。
- **想重新安装**：删除站点目录 `config/install.lock` 文件，再访问 `install.php` 即可重新走向导。
- **回调没通知到商户**：确认 notifyUrl 可公网访问，且回调地址返回纯文本 `success`，否则订单会被判为「通知失败」。
- **下单提示「监控端状态异常」**：挂机监控端需要定时心跳（`appHeart`），超过 60 秒未心跳会自动下线。
- **不要执行 composer install**：`vendor` 已随代码提交并打好兼容补丁，重装会回退适配。

---

## 五、本次适配改动清单

### 新增

| 文件 | 作用 |
| --- | --- |
| `public/install.php` | 首次安装向导：环境检测、数据库连接测试、全新建表 / 旧库迁移、生成配置与安装标记 |
| `public/index.php` | 入口兜底：未安装跳转 `install.php`；已安装且直接打开入口根路径时回退到静态首页 `index.html`，接口路由不受影响 |
| `.gitignore` | 忽略 `install.lock` 与运行时缓存日志 |

### 框架 / 库兼容修改（20 个文件）

**PHP 8 已移除语法 / API**

- 字符串花括号取值 `$str{$i}` → `$str[$i]`：2 份 `BitMatrix.php`、2 份 `DecodedBitStreamParser.php`、`db/Query.php`
- `$result.setCharAt(...)` → `$result[$i] = ...`（2 份解码器）
- `ReflectionParameter::getClass()` → `getType()` + `ReflectionNamedType` 解析（`Container.php`）

**接口签名兼容（PHP 8.1/8.4 废弃）**

- `Config.php`、`Container.php`：补 ArrayAccess / Countable / IteratorAggregate 返回类型
- `Connection.php`、`Query.php`、`RuleGroup.php`、bacon-qr-code `EcBlocks.php` / `ReedSolomonCodec.php`、php-enum `Enum.php`：隐式可空参数改显式 `?Type`
- `Enum.php`：`jsonSerialize(): mixed`
- `Request.php`：`(boolean)` → `(bool)`；`strtolower` 入参 null 强转 `(string)`
- `Loader.php`：`preg_replace_callback` 入参 null 强转 `(string)`
- `Query.php`：null 入参 `strtoupper/strpos` 强转 `(string)`；`MaskUtil.php` 浮点转 int 强转 `(int)`

**框架健壮性**

- `Error.php`：仅真正致命错误中断，Warning / Notice / Deprecated 只记日志不抛 500
- `Handle.php`：报告 / 语言包 / 模板路径容器调用加兜底，异常模板路径回退内置模板，原始异常写入日志
- `config/app.php`：异常/跳转模板路径改用 `__DIR__` 相对路径
- 两个控制器：注释废弃的 `curl_close`

> 完整代码差异见同目录补丁 `vmqphp-php85.patch`（在原始仓库根目录 `git apply vmqphp-php85.patch` 可还原全部适配）。
