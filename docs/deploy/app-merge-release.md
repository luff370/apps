# 安卓与鸿蒙应用合并上线手册

只在生产主库执行一次合并，禁止把本地已合并的表导回生产。先做 10074 → 10056，再做 10072 → 10027。两个鸿蒙客户端继续传原 ID、包名和混淆参数。10001 不合并。

**每段单独执行并检查结果。** 所有写命令失败立即停，保持入口关闭，先查批次。禁止把全文拼成脚本运行。以下为 Linux、Bash、MySQL 客户端、独立发布目录和软链接的示例。实际用发布平台时用其等价的切换和回退功能。数据库命令只在一个管理节点运行。代码、维护模式、缓存和进程操作覆盖所有节点。

## 本次核验的发布版本

本地复核的后端业务代码为 `0add613`，管理前端为 `1794dae`。本手册的最终修订在后端该提交之后，仅涉及文档。以下为本次构建的版本变量，先在构建机设置，确认发布仓库可以检出这两个提交。若改用后续提交，先复核差异并重新测试。管理端必须包含虚拟支付平台选择及解密错误保护。

```bash
BACKEND_SHA=0add61363a01d175039e3975d07930d629cd9901
ADMIN_SHA=1794daeee1c98678bd7cb8e5cefb9902f7be00ff
```

## 放行前先看这四项

1. **旧内容归属**。已确认忽略 10072 的课程 425、426，不迁移、不删除，不改动 10025 的分类 70。仅对第 3 节查出的其他新增内容另行确认。
2. **其他应用平台完整性**。全新迁移会回填所有未删除应用。已执行过回填的库若又导入旧表，必须先核对默认平台差异，再重建包名映射。缺行会影响仅传包名、账号注销、友盟统计等路径。第 4 节的覆盖查询和预览均须为零。
3. **全局登录和支付变化**。令牌丢失后不能再凭 UUID 自动恢复，旧客户端可能需要重新登录。登录校验会核对应用和用户状态。通用支付也按版本和排序选商户，回调检查业务归属和实付金额。不要清空共享缓存。抽测一个非合并应用的有效令牌、过期令牌、游客恢复及普通支付。
4. **安全回退版本**。合并前仓库基线存在固定调试口令和按 UUID 恢复会话的逻辑。本版已移除。不要直接将该基线作为回退版本。提前准备保留登录修复的上一版并在隔离库验收。旧构建未通过安全检查时，数据恢复后先保留新后端和维护状态，核实批次已失效，再决定放流。

## 本版支付规则与上线条件

沿用原发布顺序和三份迁移，无需补写历史订单平台。member_orders.platform 和 source_app_id 用作来源记录。实际发起支付时，用当前客户端平台、渠道和版本选择配置。回调按原配置 ID 验签，核对第三方应用身份、业务应用、商户、订单号、金额和流水，不依赖下单平台或客户端请求头。

- 尚未发起支付的普通会员订单可跨端支付。付款时不再查询另一端的商品价格和权益，按原订单金额扣款和原订单权益发放。待支付订单可换可用渠道和商户。更新仅匹配订单 ID 和待支付状态。并发请求可能覆盖上一次选择的商户，最终以首次合法成功通知入账的商户和流水为准。系统未自动查单或关闭上一笔，客户端取消或超时不代表交易失败。虚拟支付仍走原专用流程。
- 停写前提前关闭新支付入口，留出时间处理在途交易。旧订单的商户可能是 0 或空，不能据此断定没有发起过支付。按订单号和原商户核对未结交易，确认已成功的先入账，未结的等待、查单或由商户关闭。存在未解决的在途订单时不得开放跨端支付。避免两个商户分别收款。
- 普通应用的支付列表和下单共用筛选规则，检查同一渠道下多条配置的版本及排序。微信联系人由独立联系人表分配。支付宝验签成功后，通知 app_id 缺失或与配置不符仅记录错误日志「支付宝通知应用不匹配」，继续校验业务应用、商户和订单金额。上线后按 payment_id 与 order_no 逐笔核对该日志，避免同一商户下的不同应用错账。微信验签解密后，appid 或 mchid 不符同样只记录「微信通知商户或应用不匹配」。订单记录的是回调配置对应的商户号，须与商户账单核对。核实 pay_app_id、商户号、通知路径及订单应付金额正确，尤其是同商户多应用、历史停用配置和延迟通知。不要删除或复用原支付配置 ID。

小程序虚拟支付每个应用只保留一套配置，可选全部平台或单一平台。合并前若两端都有配置（包括停用），先确定保留哪一套、如何处理历史通知，不能直接合并。仅一端有配置时，合并后核对平台是否与原端一致。用开放端和关闭端分别验证通道列表、下单和拉起链接。

虚拟支付凭证格式和有效期不变。仅调整平台范围不会撤销已签发的有效凭证，通道仍启用时可继续在小程序预支付。查单、通知和对账沿用原流程。

## 1. 窗口前准备

- 后端和管理前端是两个 Git 仓库。先分别提交、推送、评审并锁定两个版本，确认包含三份迁移、旧 ID 配置、命令、支付改动和前端构建。保留上一个可运行版本及其依赖、静态文件、环境配置、证书和混淆文件。未提交的本地修改不会随拉取代码发布。
- 在隔离库用最新生产快照演练迁移、清单核实、合并、验收和逆序恢复。禁用外部支付、推送和真实队列。评估备份、两次改订单表、事务和恢复耗时及磁盘。检查长事务、锁、复制延迟。提前核实同名账号，避免在窗口内从零开始。
- 确认原 APP_KEY 和支付密钥可从密钥库恢复。不要执行 key:generate。确认生产 APP_ENV、数据库、缓存前缀、Redis、队列、域名和证书正确。先安排支付通知可靠暂存或确认非成功响应可重试，保留原始请求及头部，准备商户查单对账。不可对未入账通知返回成功。
- 下列变量按实际环境设置。示例假设 current 和 admin-current 均为已有软链接，新旧后端共享持久化 storage 和生产环境文件。多机须分别记录旧路径。使用受限、加密且不对 Web 开放的备份目录。MySQL 凭据文件由运维预置，权限 600，含 [client] 配置，指向写库。不要把密码放到命令行。

```bash
set -euo pipefail
umask 022
ROOT=/srv/apps
REL=release-20261224-01
NEW="$ROOT/releases/$REL"
WEB="$ROOT/admin-releases/$REL"
OLD=$(readlink -f "$ROOT/current")
OLDWEB=$(readlink -f "$ROOT/admin-current")
test -L "$ROOT/current" && test -L "$ROOT/admin-current" || exit 1
DB=apps
CNF=/secure/mysql-apps.cnf
B=/secure/backups/apps-$(date +%Y%m%d-%H%M%S)
mkdir -m 700 "$B"
printf '%s\n' "$OLD" "$OLDWEB" > "$B/previous.txt"
sql() { mysql --defaults-extra-file="$CNF" --database="$DB" --batch "$@"; }
sql -e 'SELECT DATABASE(),@@hostname,@@port,@@read_only,VERSION(); SHOW FULL PROCESSLIST;'
sql -e "SELECT TABLE_NAME,ENGINE FROM information_schema.TABLES WHERE TABLE_SCHEMA=DATABASE() AND TABLE_TYPE='BASE TABLE' AND ENGINE <> 'InnoDB';"
df -h "$B"
```

中途重新登录须恢复原变量和函数，B 指向原目录，不能重新取当前链接作为旧版本。若存在非事务业务表，先解决一致性问题再继续。

## 2. 预发布新代码，暂不切流

在构建机使用两个已审核提交，仓库地址由发布系统提供，版本使用上文核验值。若部署已有构建产物，可跳过克隆和构建。构建产物须让服务用户可读。

```bash
# 确认仓库地址和完整提交号均已设置。
: "${BACKEND_REPO:?}" "${BACKEND_SHA:?}" "${ADMIN_REPO:?}" "${ADMIN_SHA:?}"
git clone "$BACKEND_REPO" "$NEW"
git -C "$NEW" checkout --detach "$BACKEND_SHA"
git clone "$ADMIN_REPO" "$ROOT/admin-src-$REL"
git -C "$ROOT/admin-src-$REL" checkout --detach "$ADMIN_SHA"
test "$(git -C "$NEW" rev-parse HEAD)" = "$BACKEND_SHA" || exit 1
test "$(git -C "$ROOT/admin-src-$REL" rev-parse HEAD)" = "$ADMIN_SHA" || exit 1
(
  umask 022
  cd "$ROOT/admin-src-$REL"
  yarn install --frozen-lockfile
  # 本次本机使用 Node 18 和 Yarn 1 验证。旧版构建工具在 Node 18 下使用兼容参数。
  NODE_OPTIONS=--openssl-legacy-provider yarn build
  test -s dist/index.html
  mkdir "$WEB"
  cp -a dist/. "$WEB/"
)
```

按既有发布流程挂载生产 .env、storage、支付证书及环境专属文件。核对管理端生产 API 地址、静态资源权限，确保服务用户可穿越目录并写入 storage、bootstrap/cache，发布用户能更新 config/app_package_map.php。构建和运行使用生产对应的 PHP 与 Node 版本。

```bash
cd "$NEW"
(umask 022; composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction)
composer check-platform-reqs --no-dev
php artisan config:clear
php artisan env
php artisan list --raw | grep -E '^app:(merge|merge-rollback|sync-platforms|rebuild-package-map) '
php artisan migrate:status
php artisan tinker --execute='dump(DB::selectOne("SELECT DATABASE() db, @@hostname host, @@port port"));'
```

确认与 sql 输出同库同主机。检查三个目标迁移之前的依赖均已满足，其他待执行迁移另行评估。不要直接全量 migrate。

## 3. 停写和正式备份

先在网关关闭新下单和业务入口，排空进行中的请求。支付通知按预案暂存或返回可重试状态。暂停本项目定时调度、清理任务、队列、管理端编辑、独立脚本。检查没有在途写入。Laravel 维护模式不能代替以上动作。Supervisor 组名仅为示例，按实际列表逐组操作，避免影响其他项目。

```bash
cd "$OLD"
php artisan down --retry=60
sudo supervisorctl status
# 按实际组名执行，并记录原运行状态
sudo supervisorctl stop 'apps-risk-worker:*'
# 对其他本项目 worker 重复，暂停本项目 cron 或调度器
sudo supervisorctl status
cd "$NEW"
php artisan down --retry=60
sql -e 'SELECT * FROM information_schema.innodb_trx;'
```

推荐全库一致性备份，覆盖用户、订单、全部关联表、迁移记录、混淆配置及可能已存在的合并日志。另保留云快照或可按时间点恢复的 binlog。以下为 MySQL 客户端示例，例程和事件导出需要相应权限。备份失败或无法恢复时停止上线。

```bash
mysqldump --defaults-extra-file="$CNF" --single-transaction --quick \
  --skip-lock-tables --no-tablespaces --set-gtid-purged=OFF \
  --routines --events --triggers --hex-blob --default-character-set=utf8mb4 \
  "$DB" | gzip -1 > "$B/pre.sql.gz"
test -s "$B/pre.sql.gz"
gzip -t "$B/pre.sql.gz"
(cd "$B" && sha256sum pre.sql.gz > SHA256SUMS && sha256sum -c SHA256SUMS)
```

复制到受控异地存储。压缩和校验和只验证文件完整性。用独立隔离 MySQL 实例、空库、关闭事件调度和外联，验证可恢复。以下仅在恢复环境执行，严禁使用生产凭据。

```bash
LAB=/secure/isolated-mysql.cnf
mysql --defaults-extra-file="$LAB" -e 'SELECT @@hostname,@@port,@@event_scheduler;'
# 确认是隔离实例且事件调度关闭后再执行
mysql --defaults-extra-file="$LAB" -e 'CREATE DATABASE apps_restore_check CHARACTER SET utf8mb4;'
gzip -dc "$B/pre.sql.gz" | mysql --defaults-extra-file="$LAB" apps_restore_check
mysql --defaults-extra-file="$LAB" apps_restore_check -e 'SELECT COUNT(*) FROM users; SELECT COUNT(*) FROM member_orders;'
```

保存停写基线。按最终主应用、币种、支付和退款状态汇总，避免只看订单总数。记录四个应用及 10001 的包名、用户和档案数，保留原支付配置 ID。

```bash
cat > "$B/orders.sql" <<'SQL'
SELECT CASE app_id WHEN 10072 THEN 10027 WHEN 10074 THEN 10056 ELSE app_id END AS master_id,
 currency,pay_status,refund_status,COUNT(*) AS n,SUM(pay_price) AS paid_sum,SUM(refund_price) AS refund_sum
FROM member_orders WHERE app_id IN (10027,10072,10056,10074,10001)
GROUP BY master_id,currency,pay_status,refund_status ORDER BY 1,2,3,4;
SQL
cat > "$B/state.sql" <<'SQL'
SELECT id,platform,package_name,is_del FROM system_apps WHERE id IN (10027,10072,10056,10074,10001) ORDER BY id;
SELECT app_id,is_del,COUNT(*) n,SUM(is_vip) vip FROM users WHERE app_id IN ('10027','10072','10056','10074','10001') GROUP BY app_id,is_del ORDER BY 1,2;
SELECT app_id,COUNT(*) n FROM user_profile WHERE app_id IN (10027,10072,10056,10074,10001) GROUP BY app_id ORDER BY 1;
SELECT id,app_id,pay_channel,pay_type,status,RIGHT(mch_id,4) merchant_tail,notify_url FROM app_payments WHERE app_id IN (10027,10072,10056,10074,10001) ORDER BY id;
SQL
sql < "$B/orders.sql" > "$B/orders.before"
sql < "$B/state.sql" | tee "$B/state.before"
```

停写前可提前在生产只读副本执行以下核查，停写后在主库重查。第一项核对旧 ID 的内容和分类归属，第二项核对跨应用同包名，第三项核对支付配置是否可能选到不同商户。重复包名应保持原有效映射，涉及本次四个 ID 的冲突先解决。额外检查两对应用是否新增了小程序虚拟支付，若有则暂停并核对专用支付流程，不能直接套用普通支付迁移结论。

```bash
sql -e "SELECT a.id,a.app_id,a.type,a.status,a.cate_id,c.app_id category_app,
 (SELECT COUNT(*) FROM article_course l WHERE l.nid=a.id) lessons
 FROM article a LEFT JOIN content_category c ON c.id=a.cate_id WHERE a.app_id IN (10072,10074);
 SELECT id,app_id,pid FROM content_category WHERE app_id IN (10072,10074);
 SELECT package_name,GROUP_CONCAT(id ORDER BY id) owners FROM system_apps
 WHERE is_del=0 AND package_name<>'' GROUP BY package_name HAVING COUNT(*)>1;
 SELECT app_id,pay_channel,pay_type,COUNT(*) n FROM app_payments WHERE status=1
 GROUP BY app_id,pay_channel,pay_type HAVING COUNT(*)>1;
 SELECT id,app_id,status FROM app_payments WHERE pay_type='mini_virtual' AND app_id IN (10027,10056,10072,10074);" | tee "$B/exceptions.txt"
sql -N -e "SELECT BINARY TRIM(package_name),MAX(CASE id WHEN 10072 THEN 10027 WHEN 10074 THEN 10056 ELSE id END)
 FROM system_apps WHERE is_del=0 AND TRIM(package_name)<>'' GROUP BY BINARY TRIM(package_name) ORDER BY 1" > "$B/package.expected"
```

## 4. 仅迁移本次三个文件

继续保持停写，在新后端目录单节点执行。首个迁移自动复制所有未删除应用的默认平台，含 10001，原应用记录不变。第二个创建批次、用户映射、变更日志，添加支付平台和订单来源 ID。第三个新增可空订单平台。MySQL DDL 可能已部分提交，报错先查实际结构和 migrations 表，尤其第三个文件不能重复加列。

```bash
cd "$NEW"
php artisan migrate --force --path=database/migrations/2026_12_22_000001_create_system_app_platforms_table.php
php artisan migrate --force --path=database/migrations/2026_12_23_000001_create_app_merge_tables.php
php artisan migrate --force --path=database/migrations/2026_12_24_000001_add_platform_to_member_orders.php
php artisan migrate:status | grep '2026_12_2[234]_'
php artisan app:sync-platforms
sql -e "SELECT app_id,platform,package_name,is_enable FROM system_app_platforms WHERE app_id IN (10001,10027,10072,10056,10074) ORDER BY app_id,platform;
SHOW COLUMNS FROM member_orders LIKE 'platform';
SHOW COLUMNS FROM member_orders LIKE 'source_app_id';
SHOW COLUMNS FROM app_payments LIKE 'platform';
SELECT id,source_app_id,target_app_id,state FROM app_merge_batches ORDER BY id DESC LIMIT 10;"
```

应有三条已执行记录、四个待合并应用各一条原平台记录，无目标 active 批次。预期待同步为零。若有差异先查原因，仅当旧主表是正确来源且确认不会覆盖新平台配置时才执行下段。存在冲突先解决。合并后不要再用此命令修复旧 ID。

```bash
php artisan app:sync-platforms --apply
php artisan app:sync-platforms
```

无论是否执行过 --apply，都要再次确认默认配置完整。缺失、包名不一致或同步预览仍有差异时不要合并。若生产已维护其他额外平台，须逐项纳入包名基线，不得直接覆盖。

```bash
php artisan app:sync-platforms
sql -e "SELECT a.id,a.platform,a.package_name,p.package_name platform_package
 FROM system_apps a LEFT JOIN system_app_platforms p ON p.app_id=a.id AND p.platform=a.platform
 WHERE a.is_del=0 AND (p.id IS NULL OR NOT (BINARY p.package_name <=> BINARY a.package_name));"
```

## 4.1 支付核查

在合并前保存原始分布。下列查询仅作排查，不能替代商户查单。对照生产在售商品，检查不同市场的定价。商户号只展示尾号，完整值通过受控后台核实。

```bash
sql -e "SELECT app_id,platform,price,validity_type,validity,is_subscribe FROM member_products WHERE is_enable=1 AND app_id IN (10027,10072,10056,10074) ORDER BY 1,2,3;
SELECT app_id,pay_type,pay_source,COUNT(*) unpaid,SUM(COALESCE(mch_id,'0') IN ('0','')) unbound FROM member_orders WHERE pay_status='unpaid' AND app_id IN (10027,10072,10056,10074) GROUP BY 1,2,3;
SELECT id,app_id,pay_channel,pay_type,RIGHT(mch_id,4) merchant_tail,notify_url FROM app_payments WHERE status=1 AND pay_channel IN ('alipay','wechat') AND pay_type IN ('app','h5','mini') AND (COALESCE(pay_app_id,'')='' OR COALESCE(mch_id,'0') IN ('0','') OR COALESCE(notify_url,'')='');" | tee "$B/payment-check.txt"
```

最后一项期望无行。异常先核对实际配置。切换前确认历史在途交易清单已经处理完毕。

## 5. 导出并核实生产清单

```bash
php artisan app:merge 10074 10056 --dry-run --export="$B/10074.json" | tee "$B/10074.plan"
php artisan app:merge 10072 10027 --dry-run --export="$B/10072.json" | tee "$B/10072.plan"
for id in 10074 10072; do
  cp "$B/$id.json" "$B/$id.review.json"
  jq '{pairs:length,different_password:map(select(.same_password==false))|length,different_spelling:map(select(.same_spelling==false))|length,both_vip:map(select(.active_members==2))|length,archive:(map(.archive_android_count)|add // 0)}' "$B/$id.json"
done
```

两条预检均须成功。导出文件必须不存在，重新导出换新路径。本次本地演练共 58 组同名，其中 34 组密码不同，7 组登录名按数据库排序规则相等但原文不完全一致。两项可能重叠。10074 有 7 组同名、3 组密码不同、1 组原文不同，10072 分别是 51、31、6 组。以停写后的生产结果为准。清单包含用户 ID 和数据指纹。逐组对应已核实的归属记录，新增或变化项另核，不得仅凭自填登录名认定同一人。核对双方有效会员的交易、退款、订阅及权益。普通游客保留独立 UID，不按空账号合并。同名保留鸿蒙 UID 和鸿蒙密码，鸿蒙端原登录态继续可用，冲突的安卓账号停用。超额时安卓档案加密归档，前台仅留鸿蒙档案，鸿蒙无档案时可能为空，不加清理保护。

以下命令将需重点复核的 UID 对写入受限备份目录，不导出明文账号或密码。先与已核实的 UID 对逐一比对，尤其检查拼写差异，不能仅按合计数判断。未能确认的账号不要标记通过，保持停写或取消本次合并。

```bash
for id in 10074 10072; do
  jq '[.[] | select(.same_password == false or .same_spelling == false or .active_members == 2 or .archive_android_count > 0) | {source,target,same_password,same_spelling,active_members,archive_android_count}]' "$B/$id.json" > "$B/$id.check.json"
done
```

只在 review 副本中将已核实项的 verified 改为布尔值 true。不要修改其他字段、批量放行或复用本地清单。没有冲突时也须传空数组文件。以下检查只校验格式与一致性，不能证明账号归属。

```bash
for id in 10074 10072; do
  jq -e 'type=="array" and all(.[]; .verified==true)' "$B/$id.review.json"
  diff -u <(jq -S 'map(del(.verified))' "$B/$id.json") <(jq -S 'map(del(.verified))' "$B/$id.review.json")
done
```

## 6. 分两批执行，先 10074 再 10072

保持所有节点停写。每对各自提交事务，不是两对一起回滚。记录实际批次号，不能假设是本地的 1 和 2。

```bash
batches() {
  sql -e "SELECT b.id,b.source_app_id,b.target_app_id,b.state,b.created_at,
    (SELECT COUNT(*) FROM app_merge_users u WHERE u.batch_id=b.id) mapped,
    (SELECT COUNT(*) FROM app_merge_changes c WHERE c.batch_id=b.id) changes_count
    FROM app_merge_batches b ORDER BY b.id DESC LIMIT 10;"
}
active_batch() {
  local n
  n=$(sql -N -e "SELECT id FROM app_merge_batches WHERE source_app_id=$1 AND target_app_id=$2 AND state='active';")
  [[ "$n" =~ ^[1-9][0-9]*$ ]] || return 1
  printf '%s\n' "$n"
}
php artisan app:merge 10074 10056 --execute --review="$B/10074.review.json" | tee "$B/10074.execute"
batches
B74=$(active_batch 10074 10056)
echo "$B74" > "$B/10074.batch"
php artisan app:merge-rollback "$B74" --dry-run
```

核对第一批 active、映射数与预检用户数一致、恢复预览成功，再执行第二批。若失败，检查批次和日志，未确认前不重试。

```bash
php artisan app:merge 10072 10027 --execute --review="$B/10072.review.json" | tee "$B/10072.execute"
batches
B72=$(active_batch 10072 10027)
echo "$B72" > "$B/10072.batch"
php artisan app:merge-rollback "$B72" --dry-run
php artisan app:merge-rollback "$B74" --dry-run
```

命令在提交后清应用缓存、刷新 IP、设备、地区白名单。若报错但状态已 active，数据已提交，禁止重复合并。修复缓存连接后可用下段定向刷新，恢复命令提交后刷新失败也适用。不要清空共享 Redis。

```bash
php artisan tinker --execute='foreach ([10027,10072,10056,10074] as $id) { \App\Models\SystemAppPlatform::forgetCache($id); cache()->forget(sprintf(\App\Models\AppConfig::CACHE_BY_APPID,$id)); } \App\Services\User\UserWhitelistService::cacheForIp(); \App\Services\User\UserWhitelistService::cacheForDevice(); \App\Services\User\UserWhitelistService::cacheForRegion();'
```

## 7. 停写验收、切换前后台

```bash
sql -N -e "SELECT BINARY TRIM(p.package_name),MAX(p.app_id) FROM system_app_platforms p
 JOIN system_apps a ON a.id=p.app_id WHERE a.is_del=0 AND TRIM(p.package_name)<>''
 GROUP BY BINARY TRIM(p.package_name) ORDER BY 1" > "$B/package.actual"
diff -u "$B/package.expected" "$B/package.actual"
sql < "$B/orders.sql" > "$B/orders.after"
diff -u "$B/orders.before" "$B/orders.after"
sql < "$B/state.sql" | tee "$B/state.after"
sql -e "SELECT app_id,platform,package_name,is_enable FROM system_app_platforms WHERE app_id IN (10001,10027,10056,10072,10074) ORDER BY 1,2;
SELECT id,app_id,platform,pay_channel,pay_type,status,RIGHT(mch_id,4) merchant_tail,notify_url FROM app_payments WHERE app_id IN (10027,10056,10072,10074) ORDER BY id;
SELECT app_id,COUNT(*) FROM member_orders WHERE app_id IN (10072,10074) GROUP BY app_id;
SELECT app_id,COUNT(*) FROM users WHERE app_id IN ('10072','10074') AND is_del=0 GROUP BY app_id;
SELECT m.batch_id,COUNT(*) invalid_pairs FROM app_merge_users m
 LEFT JOIN users h ON h.id=m.source_user_id LEFT JOIN users a ON a.id=m.target_user_id
 JOIN app_merge_batches b ON b.id=m.batch_id
 WHERE m.batch_id IN ($B74,$B72) AND m.source_user_id<>m.target_user_id
 AND (h.id IS NULL OR a.id IS NULL OR h.is_del<>0 OR a.is_del<>1 OR h.app_id<>b.target_app_id OR a.app_id<>b.source_app_id) GROUP BY m.batch_id;
SELECT batch_id,COUNT(*) mapped,SUM(source_user_id<>target_user_id) paired FROM app_merge_users WHERE batch_id IN ($B74,$B72) GROUP BY batch_id;
SELECT batch_id,COUNT(*) archived FROM app_merge_changes WHERE table_name='user_profile' AND before_encrypted IS NOT NULL AND batch_id IN ($B74,$B72) AND after_hash=SHA2('N;',256) GROUP BY batch_id;"
```

- 订单对账无差异。invalid_pairs 查询应无行，代表同名账号归属、归档和密码继承符合预期。旧 ID 无残留订单、无未归档用户。两主应用各有安卓、鸿蒙两行，旧应用 is_del=1，原包名保留。10001 业务数据不变。
- 用户映射、同名数、归档数对照预检（无归档时查询无行）。每对合并后档案总数等于原双方总数减安卓归档数。抽查同名 UID、双会员到期日、游客、历史订单来源。付款配置编号、商户、回调地址及启停状态与基线一致，仅归属和平台按计划变化。旧混淆配置不重新生成。
- 若尚未决定放行，避免登录、保存配置、下单及回放通知。任何写入都可能使自动恢复失效。

每个节点在新目录重建包名映射，再按生产惯例缓存配置。下例使用 GNU mv 原子替换已有软链接，须确认 Nginx 实际使用这些链接。若原环境不用 config:cache，保留 config:clear 即可。按实际服务名重载 PHP-FPM、Octane 等。保持网关关闭。

```bash
cd "$NEW"
php artisan config:clear
php artisan route:clear
php artisan app:rebuild-package-map
php artisan config:cache
php artisan tinker --execute='foreach ([10072,10074] as $id) { $p=config("app_legacy.mappings.$id.package_name"); dump([$id,$p,\App\Support\Services\AppPackageMap::idByPackage($p),\App\Support\Services\AppIdentity::platform($id)]); }'
switch_release() {
  local dest=$1 link=$2 tmp="$2.next.$$"
  test -d "$dest" && test -L "$link" || return 1
  ln -s "$dest" "$tmp" && mv -Tf "$tmp" "$link"
}
switch_release "$NEW" "$ROOT/current"
switch_release "$WEB" "$ROOT/admin-current"
sudo systemctl reload php8.1-fpm
```

期望两个包名分别映射到 10027 和 10056，旧 ID 均识别为 hongmeng。确认所有实例一致，旧进程已退出，队列启动路径指向新版本。清理管理端入口 HTML 的 CDN 缓存，保留旧静态资源供回退。

## 8. 恢复流量及验证

**从允许首次写入开始，按可能需要增量恢复处理。** 在网关仍封闭时各节点退出维护，先开放受控测试入口及通知，再逐步放量。先确认通知处理可用，恢复必要消费者，核对积压后再开放新支付。恢复原本启用的队列和调度，确认定时任务没有重复实例。

```bash
cd "$ROOT/current"
php artisan up
sudo supervisorctl start 'apps-risk-worker:*'
sudo supervisorctl status
php artisan queue:failed
tail -n 100 storage/logs/laravel.log
```

按实际日志渠道和队列组替换。核查以下项目，任何支付错商户、重复发会员、串账号或数据丢失立即关闭受影响入口。

1. 后台两主应用各两平台，旧应用不再单列。10001 及另一普通应用配置、会员商品和支付方式正常。
2. 四个 ID 真机验证登录、档案、会员、协议、升级和通知。两鸿蒙测试动态混淆、固定混淆和仅包名请求。普通用户比较 app/info 字段、类型与值，预期仅 10072 联系邮箱和 10074 联系电话随主应用变更。以当日配置为准。
3. 用受控账号检查安卓和鸿蒙共享会员、档案，同名账号保留鸿蒙 UID，鸿蒙端原 token 可继续使用，冲突的安卓账号不能再登录，游客不串号。使用两对应用分别做安卓下单、鸿蒙付款和反向测试。核对未发起支付的订单使用当前端商户，订单来源字段不变。用历史平台为空的订单复测。两端有价差时核对支付参数、真实扣款和通知金额均等于原订单金额，会员时长以原订单为准。停用渠道不得发起支付。本地 10027 的 99 年商品安卓默认 288 元、鸿蒙 298 元、Google 498 元，生产以当日查询为准。在隔离环境模拟 A 失败后改选 B，以及 A、B 两种成功回调先后顺序。首次合法成功通知应入账一次，后续相同流水返回成功，不同流水触发严重告警。不要在线上故意制造双扣。
4. 经授权后按实际启用渠道各做小额真单，覆盖两应用安卓支付宝 H5 和鸿蒙支付宝 APP，微信仅测已启用渠道。核对商户、金额、流水、通知成功、订单 paid、会员只发一次。通过商户平台重发同笔通知验证幂等。不要为验收启用停用渠道。此前本地模拟未覆盖真实验签。
5. 对停写期间的通知按商户流水逐笔对账。过期通知按提供方重发或官方查单流程处理，不伪造签名或手改 paid。核查异常日志、回调非成功率、失败任务、退款和权益，确认无遗漏后恢复清理任务。放量后首小时和次日再核一次。

### 切换支付渠道时的对账与告警

放量前确认有人接收以下告警，有权限查询两个商户账单并按原路退款。若不能处理重复扣款，暂缓开放跨商户切换。系统按首次收到的合法成功通知发一次会员，不能阻止第三方两次扣款，也不会自动退款。错误日志不代表已退款。不要仅凭客户端失败或取消判断未扣款。

```bash
grep -Eh '同一订单收到不同支付流水|订单切换商户后收到原渠道通知|微信通知商户或应用不匹配|支付宝通知应用不匹配|会员订单支付成功回调处理失败' storage/logs/laravel*.log | tail -n 80
```

若采用集中日志，按相同关键词检索全部节点。按以下步骤处置。

1. 出现「订单切换商户后收到原渠道通知」时核对订单号、实际成功流水、两个渠道的商户账单。首笔已经到账时停止继续付款，确认其他交易已失败或关闭。
2. 出现「同一订单收到不同支付流水」时立即暂停受影响的支付入口，保留通知、订单和两笔流水。系统保留首笔，另一笔通知返回失败，平台可能重试。按订单号和两笔流水分别查单，确认双扣后按商户流程原路退回多收的一笔，记录退款单号并复核退款完成。不得直接改订单或重复发会员。
3. 微信或支付宝身份异常时核对回调配置编号、签名验证结果、真实收款商户和金额。异常持续或错账时关闭对应入口。数据库回滚不能撤销商户实际收款。

## 9. 故障处理与回滚

第一步始终是网关停写、保护支付通知、停消费者和调度、排空在途请求。新代码仍须保留。再做一次故障现场快照，保留新旧版本、日志、原 APP_KEY、批次和 binlog。后续操作均在新代码目录进行。若 shell 因报错退出，先恢复第 1 节的原变量、sql 函数及第 6、7 节的函数定义，不重跑合并或发布命令。

```bash
cd "$NEW"
php artisan down --retry=60
# 只有合并表已经存在时才查批次
batches
```

**A. 没有任何已提交的合并。** 若迁移未开始或只有新增表、列且未修改业务数据，可保留扩展结构，跳至 D 切回旧代码。DDL 失败先核实结构，不执行 migrate:rollback、migrate:fresh 或删除平台表。

**B. 已提交且仍能自动恢复。** 根据数据库中实际 active 批次选择命令。第二批失败时，若第二批已 active，也必须先恢复它。只有第一批 active 就只执行 10074 对应命令。两批都在时先对两批全部预览，任一拒绝则转 C，不做部分恢复。按执行的逆序恢复。

```bash
# 仅对已 active 的批次运行相应行
B72=$(active_batch 10072 10027)
php artisan app:merge-rollback "$B72" --dry-run
B74=$(active_batch 10074 10056)
php artisan app:merge-rollback "$B74" --dry-run
```

```bash
# 两批均通过预览时先恢复 10072；若此批从未提交，跳过本段
php artisan app:merge-rollback "$B72" --execute
batches
```

```bash
# 确认上一步已 rolled_back，或只有第一批提交
php artisan app:merge-rollback "$B74" --execute
batches
sql < "$B/orders.sql" > "$B/orders.restored"
sql < "$B/state.sql" > "$B/state.restored"
diff -u "$B/orders.before" "$B/orders.restored"
diff -u "$B/state.before" "$B/state.restored"
php artisan app:rebuild-package-map
```

确认两个旧 ID 恢复、四个平台归属与原包名正确、无目标 active、订单及用户基线一致。若回滚报错先查状态，已 rolled_back 但缓存失败时按第 6 节修复缓存，不重复回滚。保留日志及密钥。

**C. 有新增数据、校验不符、密钥缺失或恢复失败。** 停止自动恢复，保留兼容旧 ID 的新后端，优先修复问题再放量。禁止只回旧后端、强改摘要或状态、覆盖线上全库。把第 3 节备份恢复至独立实例，在另一副本保留故障现场。利用批次用户映射、订单来源、商户流水和 binlog 逐笔核对增量账号、密码、档案、付款、退款、会员及订阅。对无法确定来源的共享数据人工确认。只有在隔离库完成修复演练和全量对账后才能切换，不能用一条通用 SQL 无损拆分。

**D. 切回前后台。** 仅在 A 或 B 的条件已满足且旧版本已经通过登录安全检查后执行。若原路径包含调试登录逻辑，将 OLD 指向预先验收过的安全回退构建，禁止直接切回该路径。各节点使用记录的原路径，恢复原版本的配置和包名文件，不能让旧代码使用新合并映射。旧版若没有重建命令，直接恢复旧版原文件。先保持网关关闭。

```bash
OLD=$(sed -n '1p' "$B/previous.txt")
OLDWEB=$(sed -n '2p' "$B/previous.txt")
# SAFE_BACKEND 必须指向预先验证过的安全回退版本。
OLD=${SAFE_BACKEND:?请指定已通过安全检查的后端目录}
switch_release "$OLD" "$ROOT/current"
switch_release "$OLDWEB" "$ROOT/admin-current"
cd "$ROOT/current"
php artisan config:clear
php artisan route:clear
# 仅在原部署启用配置缓存时执行
php artisan config:cache
sudo systemctl reload php8.1-fpm
php artisan up
sudo supervisorctl start 'apps-risk-worker:*'
sudo supervisorctl status
```

按原清单恢复其他进程、调度和前端缓存。先受控检查四个独立 ID 的登录、档案、会员、混淆、支付渠道和通知，确认积压流水对账后再开放。后续再次发布必须重新备份、核对默认平台并导出新清单。
