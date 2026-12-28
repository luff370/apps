# 支付宝自动续费上线与调试

适用场景：Android App 购买自动订阅会员，走支付宝「支付并签约」。普通支付宝 App 支付、微信、苹果订阅不走这套逻辑。

客户端拉起方式不变，仍然使用下单接口返回的 `pay_string`。

## 1. 流程

1. App 创建会员订单。商品 `is_subscribe=1` 时，订单 `type=2`。
2. App 调用 `POST /api/payment/order`，`pay_channel=alipay`，`pay_type=app`。
3. 服务端生成支付并签约订单串，同时写入一条 `pending` 协议。
4. 用户在支付宝完成支付和签约。
5. 支付成功通知和签约成功通知都发到固定回调。支付成功后开通会员；签约成功后保存 `agreement_no`。
6. 到期后定时任务用 `agreement_no` 扣下一期。
7. 用户在支付宝里解约后，应用网关收到解约通知。协议停止续费，已支付会员保留到原到期日。

商家扣款不支持沙箱，调试必须用正式环境。

## 2. 支付宝侧配置

以文墨天机为例。收款应用是开放平台里的「文墨天机pro」，支付宝 AppID `2021006154682726`。不要配到「应用2.0签约」`2021004167629043`。

| 位置 | 要确认的内容 |
|---|---|
| 开放平台 → 文墨天机pro → 可调用产品 | 同时有 **APP支付** 和 **商家扣款** |
| 开放平台 → 开发设置 → 应用网关 | `https://storeapi.appasd.com/api/payment/alipay/notify` |
| 开放平台 → 开发设置 → 接口加签 | 保持现有证书模式，不要重新生成密钥 |
| 商家平台 → 产品中心 → 商家扣款 | 状态已生效，交易场景包含 App |
| 商家平台 → 商家扣款 → 功能管理 | 记下场景码。默认模板是 `INDUSTRY\|DEFAULT_SCENE` |

应用网关按支付宝 AppID 配置，一个 AppID 只能填一个地址。`2021006154682726` 目前还被文墨紫微斗数、问真紫薇斗数、文墨八字、文墨问真、宫神星、倪师排盘共用，这些应用共用这一条网关。

普通支付回调不用改。现有地址仍是：

`https://storeapi.appasd.com/api/payment/alipay/1024/notify`

支付并签约时，服务端会把 `notify_url` 和 `sign_notify_url` 都设成固定回调，不使用上面这个带配置 ID 的地址。

通知是明文 POST，`app_id` 可以直接读取。服务端用该 AppID 的证书验签。`sign` 是签名，不是加密。

## 3. 本系统配置

### 3.1 发布代码并执行迁移

线上需要包含：

- 固定回调 `POST /api/payment/alipay/notify`
- 支付并签约
- 定时任务 `alipay:agreement-renew`

外层 App 支付产品码必须是 `QUICK_MSECURITY_PAY`。`GENERAL_WITHHOLDING` 只放在 `agreement_sign_params.product_code`。

在正式库执行：

```bash
php artisan migrate --force
```

迁移会新增 `alipay_agreements`，并给 `system_payments` 增加 `alipay_sign_scene`。

确认线上 `APP_URL` 是支付宝能访问的 HTTPS 地址。固定回调由 `APP_URL` 生成。本地 `http://lc.apps.com` 收不到支付宝通知。

确认服务器在跑 Laravel 调度：

```bash
php artisan schedule:run
```

续费任务时间是每天 10:00、16:00、20:00。支付宝只允许北京时间 7:00 到 22:00 扣款。

### 3.2 后台支付配置

路径：系统 → 支付通道 → 汉润（文墨天机app），商户号 / AppID `2021006154682726`。

- 证书路径保持现有配置，例如 `/cert/alipay/2021006154682726/appCertPublicKey.crt`
- 「签约场景码」填写商家平台模板上的值。留空时，服务端传 `INDUSTRY|DEFAULT_SCENE`
- 通道保持启用

路径：应用 → 支付配置 → 文墨天机 → 支付宝 APP。

- 支付配置 ID：`1024`
- 状态：启用
- 支付宝 AppID：`2021006154682726`

### 3.3 会员商品

路径：应用 → 会员商品。自动订阅需要同时满足：

| 字段 | 要求 |
|---|---|
| 自动订阅 | 开启 |
| 平台 | 与客户端渠道一致，文墨天机安卓商品当前是 `android` |
| 状态 | 启用。未启用时商品列表不会返回 |
| 扣款周期 | 月、周或年。周订阅按 7 天传给支付宝 |
| 售价 | 首期实付，不能低于续费价的三分之一 |
| 续费价 | 大于 0，且不超过 100 元。不填时按售价续费 |

文墨天机当前商品「连续包月」还不能直接调试：

- 商品 ID `82`
- 状态未启用
- 售价 `0.01`，续费价 `29`
- `0.01` 低于 `29` 的三分之一，下单会被拒绝

调试前把售价调到至少 `9.67`，再启用商品。建议先用小额，例如首期 `9.90`、续费 `29.00`，或首期和续费都设成不超过 `100` 的测试价。

## 4. 调试步骤

1. 用文墨天机安卓包登录一个测试账号。
2. 拉取会员商品，确认「连续包月」已出现，并记下 `product_id`。
3. 创建订单：`POST /api/member/order`，body 为 `{"product_id": 82}`。
4. 发起支付：`POST /api/payment/order`。

```json
{
  "order_no": "订单号",
  "order_type": "member",
  "pay_channel": "alipay",
  "pay_type": "app"
}
```

5. 用返回的 `pay_string` 拉起支付宝。支付页应同时出现扣款协议，而不只是普通付款。
6. 支付完成后查订单和协议。

```sql
SELECT order_no, pay_status, pay_price, trade_no, is_subscribe
FROM member_orders
WHERE order_no = '订单号';

SELECT id, status, external_agreement_no, agreement_no, sign_scene,
       next_deduct_date, last_error
FROM alipay_agreements
WHERE first_order_no = '订单号';
```

成功标准：

- `member_orders.pay_status = paid`
- 用户会员已延长
- `alipay_agreements.status = normal`
- `agreement_no` 不为空
- `next_deduct_date` 约为首期支付日加一个周期

7. 在支付宝中打开该协议并解约。再查协议，`status` 应变为 `unsign`。会员在原到期日前仍有效。

日志关键字：

- `AlipayNotify data`
- `Alipay Notify Error`
- `支付宝续费扣款失败`

## 5. 续费怎么测

连续包月的下一次扣款大约在一个月后。不要为了测试把线上周期改短，支付宝按天扣款最短也是 7 天。

到期后可以手动执行：

```bash
php artisan alipay:agreement-renew
```

只在 7:00 到 22:00 之间会真正扣款。成功后会新增一笔备注为「支付宝自动续费」的已支付订单，并再次延长会员。失败时看 `alipay_agreements.last_error`。

## 6. 常见失败

| 现象 | 先查什么 |
|---|---|
| 下单提示首期金额低于续费价三分之一 | 商品售价和续费价 |
| 下单提示自动续费请使用支付宝 App 支付 | 请求里的 `pay_type` 不是 `app` |
| 能付款，但支付页没有签约 | 商品是否订阅单；服务端是否已部署支付并签约代码 |
| 支付成功，协议一直是 `pending` | 固定回调是否可达；日志里有没有签约通知；场景码是否和商家平台一致 |
| 回调验签失败 | 通知里的 `app_id` 是否等于支付通道 AppID；证书是否对应该 AppID |
| 解约后协议仍是 `normal` | 应用网关是否已填固定回调；解约通知是否到达 |
| 到期没有扣款 | 调度是否执行；当前是否在 7:00 到 22:00；`next_deduct_date` 是否为当天或前一天；`last_error` |

## 7. 这一版还没有的能力

- App 内取消自动续费。用户目前只能在支付宝里解约。
- 主动查询签约结果。通知丢失时，先查 `alipay_agreements`。
- 扣款前 5 天提醒。

这些不影响首期支付并签约调试，正式对用户开放前需要补上。
