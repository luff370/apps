# App 拉起微信小程序支付

原生 App 不直接调微信支付。App 创建订单后向后端获取 URL Link，打开该订单对应的小程序页面。微信支付将外部 App 跳转小程序付款列为不支持的场景，成功打开页面后仍可能无法调起收银台。见[微信支付商户常见问题](https://pay.wechatpay.cn/doc/v3/merchant/4012791910)。会员是否到账以微信服务器回调为准，`wx.requestPayment` 的成功回调只表示收银台完成。

接口统一返回：

```json
{ "status": 200, "msg": "success", "data": {} }
```

失败时 `status` 为 `400`，原因在 `msg`。

App 侧接口与现有接口一样，携带 Device-Env。创建订单和生成链接还要带登录态。小程序预下单这两个都不要带。

## 流程

1. App 创建会员订单，拿到 `order_no`。
2. App 拉取支付通道，找到 `pay_channel=wechat` 且 `pay_type=mini` 的一条。
3. App 用订单号获取 URL Link，原样打开返回的 HTTPS 链接。
4. 小程序用 `wx.login` 的 code 向服务端预下单。
5. 小程序用返回参数调用 `wx.requestPayment`。
6. App 从小程序返回后轮询订单状态，直到 `pay_status` 为 `paid`。

## 1. 创建订单

`POST /api/member/order`

需要登录态。

```json
{ "product_id": 1 }
```

```json
{
  "status": 200,
  "msg": "success",
  "data": { "order_no": "202412030154001234" }
}
```

## 2. 支付通道

`POST /api/payment/channels`

在返回列表里取微信小程序这一条：

| 字段 | 说明 |
| --- | --- |
| pay_channel | 固定 `wechat` |
| pay_type | 固定 `mini` |
| pay_app_id | 小程序 AppID |

## 3. 获取并打开 URL Link

`POST /api/payment/mini/url-link`，携带 Device-Env 和创建订单时的登录态。

```json
{ "order_no": "202412030154001234", "env_version": "trial" }
```

可选字段 `env_version` 指定目标小程序版本：`release` 正式版（省略时默认），`trial` 体验版，`develop` 开发版。其他值返回业务错误。版本选择仅在微信外打开链接时生效，测试账号需有对应版本的访问权限。响应中的 `data.env_version` 是后端发给微信的目标版本。

成功响应示例（链接为示意值）：

```json
{ "status": 200, "msg": "success", "data": { "url_link": "https://wxaurl.cn/example", "env_version": "trial" } }
```

App 使用系统打开 HTTPS 链接的能力打开 `data.url_link`。后端已将订单号写入页面参数，客户端无需拼接。链接有效期为 1 天，过期后可为自己的未支付订单重新申请。接口返回失败时展示 `msg`。用户手动切回 App 后按第 5 节查单，不依赖 SDK 回跳。

## 4. 小程序预下单

支付页的页面注册、点击支付和错误处理见 [小程序支付页操作说明](wechat-mini-program-pay.md)。

支付页从启动参数取出 `order_no`，先调用 `wx.login()` 得到 `code`，再请求：

`POST /api/payment/mini/prepay`

不带 Device-Env，不带 App 登录态。`code` 只能使用一次，失败后要重新 `wx.login`。

```json
{
  "order_no": "202412030154001234",
  "code": "wx.login 返回的 code"
}
```

```json
{
  "status": 200,
  "msg": "success",
  "data": {
    "order_no": "202412030154001234",
    "amount": "68.00",
    "pay_channel": "wechat",
    "pay_type": "mini",
    "appId": "wx123",
    "timeStamp": "1733150000",
    "nonceStr": "随机串",
    "package": "prepay_id=wx201410272009395522657a690389285100",
    "signType": "RSA",
    "paySign": "签名"
  }
}
```

然后调起收银台：

```javascript
wx.requestPayment({
  timeStamp: data.timeStamp,
  nonceStr: data.nonceStr,
  package: data.package,
  signType: data.signType,
  paySign: data.paySign
})
```

`timeStamp`、`nonceStr`、`package`、`paySign` 原样传入，不要改类型或重新拼接。

## 5. 查询支付结果

`POST /api/payment/order/status`

App 从小程序返回后调用。不需要登录态。

```json
{ "order_no": "202412030154001234" }
```

```json
{
  "status": 200,
  "msg": "success",
  "data": { "pay_status": "unpaid" }
}
```

`pay_status` 为 `paid` 表示支付完成，`unpaid` 表示未支付。建议间隔约 1 秒轮询，拿到 `paid` 或用户离开支付页后停止。
