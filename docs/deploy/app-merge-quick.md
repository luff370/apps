# 应用合并上线 · 极简版

后端 `c679656`，管理前端 `1794dae`。按顺序分段执行，任一步报错就停止，保持停写。第 2、3 步只在一台服务器的新后端目录执行一次。

## 1. 发布前准备与停写

按现有发布流程准备好新后端及依赖、后台前端构建产物，保留生产环境配置和原 APP_KEY，暂不切流。暂停新支付，处理在途交易，关闭外部写入，暂停队列和定时任务，支付通知保留重试。

在各节点当前后端目录执行维护命令。新旧版本不共享维护状态时，新目录也执行一次。

```bash
php artisan down --retry=60
```

## 2. 在新后端目录执行三份迁移

```bash
set -e
php artisan config:clear
php artisan migrate --force --path=database/migrations/2026_12_22_000001_create_system_app_platforms_table.php
php artisan migrate --force --path=database/migrations/2026_12_23_000001_create_app_merge_tables.php
php artisan migrate --force --path=database/migrations/2026_12_24_000001_add_platform_to_member_orders.php
```

## 3. 合并两对应用

正式命令要求传入生产同名账号清单。以下命令在同一个 Bash 会话执行。

```bash
D=$(mktemp -d)
echo "$D"
php artisan app:merge 10074 10056 --dry-run --export="$D/10074.json"
php artisan app:merge 10072 10027 --dry-run --export="$D/10072.json"
vi "$D/10074.json" "$D/10072.json"
```

仅将已确认归属的记录改为 `"verified": true`，其他字段不动。空清单保留 `[]`。有未确认账号时暂停。先执行第一批，成功后再执行第二批。

```bash
php artisan app:merge 10074 10056 --execute --review="$D/10074.json"
php artisan app:merge 10072 10027 --execute --review="$D/10072.json"
```

## 4. 切换版本并恢复服务

每台服务器在新后端目录执行。原环境不用配置缓存时省略最后一行。

```bash
php artisan config:clear
php artisan route:clear
php artisan app:rebuild-package-map
php artisan config:cache
```

切换前后台到新版本，按原部署方式重载 PHP 服务。在新后端目录执行：

```bash
php artisan up
```

恢复队列、定时任务及支付通知，处理积压后再开放业务流量和新支付。无需重新生成 API 混淆别名。
