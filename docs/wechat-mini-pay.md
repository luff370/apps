# App 拉起微信小程序支付

原生 App 不直接调微信支付。App 创建订单后拉起小程序，由小程序完成支付。会员是否到账以微信服务器回调为准，`wx.requestPayment` 的成功回调只表示收银台完成。

接口统一返回：

```json
{ "status": 200, "msg": "success", "data": {} }
```

失败时 `status` 为 `400`，原因在 `msg`。

App 侧接口与现有接口一样，携带 Device-Env。创建订单还要带登录态。小程序预下单这两个都不要带。

## 流程

1. App 创建会员订单，拿到 `order_no`。
2. App 拉取支付通道，找到 `pay_channel=wechat` 且 `pay_type=mini` 的一条。
3. App 用微信开放平台 SDK 拉起小程序。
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
| mini_original_id | 小程序原始 ID，`gh_` 开头，拉起时用 |
| mini_path | 支付页路径，当前为 `pages/pay/index` |

## 3. App 拉起小程序

使用微信开放平台移动应用 SDK。

| 参数 | 值 |
| --- | --- |
| userName | `mini_original_id` |
| path | `pages/pay/index?order_no={order_no}` |
| miniprogramType | 正式版。体验版、开发版仅用于联调 |

移动应用和小程序必须绑定在同一个微信开放平台账号下。iOS 需要 Universal Links，Android 需要应用包名和签名。

## 4. 小程序预下单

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

App 从小程序返回后调用。需要 Device-Env，不需要登录态。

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
