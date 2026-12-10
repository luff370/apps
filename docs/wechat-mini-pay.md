# App 拉起微信小程序支付

光色包和单次购买会员使用本页的[微信虚拟支付流程](#光色包和单次会员的微信虚拟支付)。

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

## 光色包和单次会员的微信虚拟支付

### 微信公众平台

1. 在目标小程序开通「虚拟支付」，从基本配置取得 OfferID 和现网 AppKey。AppID 和 AppSecret 在小程序的开发设置里。
2. 在「道具管理」为每个光色包和单次会员档位创建并发布道具。记录微信道具 ID，发布价格要和后端商品的售价一致。
3. 在虚拟支付的发货推送配置中启用「道具发货通知」，填写 `https://你的域名/api/payment/mini/virtual/notify/<小程序AppID>`。消息格式选 JSON，加密方式选安全模式，填写 Token 和 EncodingAESKey。这里填小程序的 `wx…` AppID。
4. 在小程序的服务器域名设置中，将后端 HTTPS 域名加入 request 合法域名。如需支持 iOS，在微信公众平台完成该小程序的 iOS 虚拟支付配置，并分别用 iOS 和安卓真机验证实际购买入口。

参见[腾讯云小程序虚拟支付接入指南](https://docs.cloudbase.net/integration/wechat-virtual-pay#前置条件)。

### 后端部署

在服务端环境变量里填写下列配置。`VIRTUAL_LOCAL_APP_ID` 是本系统后台的数字应用 ID。小程序身份默认从该应用已启用的微信小程序支付通道读取。需要指定另一小程序时，同时配置 `VIRTUAL_MINI_APP_ID` 和 `VIRTUAL_MINI_APP_SECRET`。

```dotenv
VIRTUAL_LOCAL_APP_ID=你的后台应用ID
VIRTUAL_OFFER_ID=微信后台的OfferID
VIRTUAL_APP_KEY=现网AppKey
VIRTUAL_ENV=0
VIRTUAL_PUSH_TOKEN=推送Token
VIRTUAL_PUSH_AES_KEY=推送EncodingAESKey
```

在应用管理的产品编辑页，为现有商品填写「微信虚拟道具 ID」。会员继续使用原来的商品售价和会员时长，原「产品ID」用于现有客户端。光色包额外填写用于解锁的稳定权益标识。

部署时执行 `php artisan migrate`，按部署流程刷新配置缓存，并保持 Laravel 的每分钟调度运行。已经使用 `WECHAT_VIRTUAL_PAY_APPS` 的部署，应在迁移时保留原配置以导入商品映射。迁移会把原虚拟支付订单归入 `member_orders`，已开通会员的订单会保留同一条会员记录。切换期间先暂停旧版本的虚拟付款入口与查单，避免迁移时旧版本继续往旧表写入。

沙箱使用独立的测试后端和数据库，设置 `VIRTUAL_ENV=1` 和 `VIRTUAL_SANDBOX_APP_KEY`。正式环境使用 `VIRTUAL_ENV=0` 和 `VIRTUAL_APP_KEY`。

### App 发起购买

以下接口都使用 App 已有的登录态和 Device-Env。请求和响应沿用现有的 `status`、`msg`、`data` 格式。

| 操作 | POST 路径 | 请求字段 |
| --- | --- | --- |
| 获取会员产品 | `/api/member/list` | 按原方式调用。 |
| 创建会员订单 | `/api/member/order` | `product_id` 用列表返回的本系统商品 ID，`pay_type` 填 `mini_virtual`。建议传 `request_id`，网络重试复用同一个 UUID。 |
| 获取小程序链接 | `/api/payment/mini/url-link` | `order_no`，可选 `env_version`（默认 `release`，也支持 `trial`、`develop`）。 |
| 查询到账状态 | `/api/payment/order/status` | `order_no`。返回 `data.pay_status`，到账时为 `paid`。 |
| 查询已购光色包 | `/api/payment/mini/virtual/entitlements` | 无。读取 `data.light_packs`，按返回的权益标识解锁。 |

创建订单返回 `data.order_no` 和有效期一小时的 `data.payment_token`。直接打开 `data.url_link`，后端会把订单号和支付凭证放进 `pages/pay/index` 的页面参数。凭证过期后，由登录用户为该未支付订单重新获取链接。

### 小程序支付页

在 `pages/pay/index` 的 `onLoad(options)` 保存 `options.order_no` 和 `options.payment_token`。用户点击付款按钮后调用下方函数。小程序接口通过支付凭证识别订单，使用普通 JSON 请求。

```javascript
const apiHost = 'https://你的域名'

function postVirtualPayment(endpoint, payload) {
  return new Promise((resolve, reject) => {
    wx.request({
      url: `${apiHost}/api/payment/mini/virtual/${endpoint}`,
      method: 'POST',
      data: payload,
      success({ data }) {
        if (data?.status === 200) {
          resolve(data.data)
        } else {
          reject(new Error(data?.msg || '请求失败，请稍后重试'))
        }
      },
      fail: reject,
    })
  })
}

async function payVirtualOrder(orderNo, paymentToken) {
  const credentials = { order_no: orderNo, payment_token: paymentToken }
  const { code } = await wx.login()
  const { mode, signData, paySig, signature } = await postVirtualPayment('prepay', {
    ...credentials,
    code,
  })

  await new Promise((resolve, reject) => {
    wx.requestVirtualPayment({ mode, signData, paySig, signature, success: resolve, fail: reject })
  })

  return postVirtualPayment('status', credentials)
}
```

`signData` 是签名时使用的原样字符串。每次申请支付签名都重新调用 `wx.login()`。同一订单首次申请签名时绑定付款微信账号。界面以服务端的 `data.status` 为准，`paid` 表示权益已发放，`pending` 时显示「正在确认支付」并稍后再查，`closed` 时可重新下单。

定时任务会查漏掉通知的订单。客服可使用 `php artisan wechat-virtual-pay:reconcile --order=订单号` 手动补查。此流程覆盖一次性购买和到账，自动续订与退款后的权益回收需要另行接入。
