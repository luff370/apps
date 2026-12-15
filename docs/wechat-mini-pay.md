# App 拉起微信小程序支付

单次购买会员使用本页的[微信虚拟支付流程](#单次会员的微信虚拟支付)。

下面的旧流程使用普通微信支付。App 创建订单后向后端获取 URL Link，打开该订单对应的小程序页面。普通微信支付将外部 App 跳转小程序付款列为不支持的场景，成功打开页面后仍可能无法调起收银台。会员是否到账以微信服务器回调为准，`wx.requestPayment` 的成功回调表示收银台操作完成。 [微信支付商户常见问题](https://pay.wechatpay.cn/doc/v3/merchant/4012791910)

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

支付页的页面注册、点击支付和错误处理见[普通小程序支付页操作说明](wechat-mini-program-pay.md#普通小程序支付)。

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

## 单次会员的微信虚拟支付

### 部署

1. 部署本版后端和管理后台，执行 `php artisan migrate --force`。虚拟支付迁移为支付配置和会员商品增加所需字段，并创建 `wechat_virtual_orders` 保存签名和查单所需的信息。升级时也会扩容旧库的 `member_orders.pay_source`，使其可以保存 `mini_virtual`。会员订单、实付金额和到账状态都在原 `member_orders`。
2. 确认 Laravel 的 `schedule:run` 每分钟运行。用 `php artisan schedule:list` 确认已注册 `wechat-virtual-pay:reconcile`，该任务用来补查未收到通知的订单。
3. 在微信公众平台的「开发管理 → 开发设置 → 服务器域名」把实际后端 HTTPS 域名加入小程序的 request 合法域名。上传含 `pages/pay/index` 的小程序构建，将该构建设为体验版，并给真机测试账号添加体验权限。

### 应用支付配置

1. 在「应用管理 → 支付配置」为目标应用新增一条记录，「支付渠道」选「微信支付」，「支付类型」选「小程序虚拟支付」。各支付类型的「支付通道」下拉都只显示「系统管理 → 支付配置」中当前渠道已启用的商户。普通小程序支付和虚拟支付可以选同一个商户。编辑已有记录时，可以保留当前商户绑定。
2. 填目标小程序的「小程序 AppID」和「小程序密钥」（AppSecret）。两项可在微信公众平台的「开发管理 → 开发设置」查看。OfferID 和「现网 AppKey」从同一小程序的「虚拟支付 → 基本配置」获取，后端用这两项签名。
3. 填「通知 Token」和「EncodingAESKey」，两项分别用于校验微信通知和解密通知内容。保存并启用记录，再打开编辑页复制「支付成功通知」地址。部署时可直接在后台完成这些设置。
4. 在产品编辑页为原有的单次会员商品填写「微信虚拟道具 ID」。例如，现有月会员填 `month_member`。订单继续沿用原商品的价格和会员时长。

虚拟支付配置统一在应用支付后台填写。停用后台记录后，隐藏付款入口并停止新下单，已发起支付的订单继续接收通知和查单。更换小程序或 OfferID 前，先处理完原配置下已发起支付的订单。

#### 支持版本怎么填

在新增的「小程序虚拟支付」记录里填写**首次支持 `wechat + mini_virtual` 的 App 版本号**。例如 App 从 `2.6.5` 开始支持，就填 `2.6.5`。字段接受 `6.5`、`2.6.5` 这类纯数字版本号，使用客户端实际发送的版本号格式。后端读取 `/api/payment/channels` 请求的 `App-Version`，请求头缺省时读取 `Device-Env` 的 `app_version`。小程序体验版继续通过生成链接时的 `env_version: "trial"` 选择。

| 「支持版本」 | App 版本 | `/api/payment/channels` 的虚拟支付结果 |
| --- | --- | --- |
| `2.6.5` | `2.6.4` 或缺少版本 | 隐藏 `wechat + mini_virtual` |
| `2.6.5` | `2.6.5` 或更高 | 配置齐备且通道启用时返回 `wechat + mini_virtual` |
| 留空 | 任意版本 | 配置齐备且通道启用时返回 `wechat + mini_virtual` |

普通「小程序」记录继续按自己的配置返回 `wechat + mini`。联调时用一个低于门槛的 App 版本和一个达到门槛的版本各请求一次，确认两者继续收到各自可用的普通支付通道，虚拟支付只出现在达到门槛的版本。共用小程序页面的分流示例见[共用支付页](wechat-mini-program-pay.md#共用支付页)。

### 微信公众平台

在同一 AppID 的微信公众平台打开「虚拟支付 → 基本配置 → 发货推送配置」，启用「道具发货通知」。使用以下配置，保存时等待微信的 URL 校验通过。

| 微信配置项 | 填写内容 |
| --- | --- |
| URL | 粘贴应用后台编辑页的「支付成功通知」。地址形如 `https://你的后端域名/api/payment/mini/virtual/notify/<小程序AppID>`。 |
| Token | 与应用后台的「通知 Token」完全一致。 |
| EncodingAESKey | 与应用后台的「EncodingAESKey」完全一致，长度为 43 个字符。 |
| 消息格式 | JSON |
| 消息加密方式 | 安全模式 |

在「道具管理」将测试道具发布到现网，确认现网道具 ID 和会员售价与应用后台一致。体验版联调也使用现网道具。需要验证 iOS 时，先为该小程序开通 iOS 虚拟支付能力，再用 iOS 真机购买。参见[腾讯云小程序虚拟支付接入指南](https://docs.cloudbase.net/integration/wechat-virtual-pay)。

### App 调用顺序

复用 App 现有的请求封装。列表、下单和生成链接需要登录态。App 查单接口沿用同一套设备和应用信息。应用 ID 从 `App-Id` 请求头或 `Package-Name` 的映射取得，应用版本、市场渠道、平台和登录 Token 按原来的请求头或 Device-Env 传递。列表沿用现有语言和平台筛选。业务成功时响应为 `{"status":200,"msg":"success","data":...}`，业务失败时展示 `msg`。

| 操作 | POST 路径 | 请求体示例 | 使用返回值 |
| --- | --- | --- | --- |
| 获取可用支付通道 | `/api/payment/channels` | `{}` | 在 `data[]` 查找 `pay_channel: "wechat"`、`pay_type: "mini_virtual"`。该项与其他方式一起按通道启用状态和支持版本返回。 |
| 获取会员产品 | `/api/member/list` | `{}` | 从 `data[]` 取 `id`、`name`、`price`（元）、`validity` 和 `validity_type`。虚拟支付入口使用已配置 `wechat_virtual_product_id` 的单次购买档位。 |
| 创建会员订单 | `/api/member/order` | `{"product_id":101,"pay_type":"mini_virtual","request_id":"550e8400-e29b-41d4-a716-446655440000"}` | 保存 `data.order_no`。响应也有一小时有效的 `data.payment_token`。 |
| 获取小程序链接 | `/api/payment/mini/url-link` | `{"order_no":"58741203960482713596","env_version":"trial"}` | 直接打开 `data.url_link`。后端把订单号和支付凭证放进目标页面参数。 |
| App 查询到账 | `/api/payment/order/status` | `{"order_no":"58741203960482713596"}` | `data.pay_status` 为 `paid` 后刷新会员信息。未支付为 `unpaid`，关闭为 `closed`。 |

`product_id` 取当前列表选中项的 `id`。后端从该商品读取微信道具 ID、价格和会员时长。`request_id` 可选，建议每次用户发起购买时生成一个 UUID，同一笔请求超时重试时复用它。

客户端按 `pay_channel` 和 `pay_type` 一起识别支付方式。`wechat + mini_virtual` 在 `/api/member/order` 下单后走虚拟支付流程，`wechat + mini` 对应普通小程序支付。虚拟支付通道返回小程序 AppID（`pay_app_id`）和支付页路径（`mini_path`）。打开小程序时用 `/api/payment/mini/url-link` 返回的完整链接。

新虚拟订单使用 20 位数字订单号，已有的 `V` 开头订单号仍可使用。客户端将 `order_no` 作为字符串原样传递。

`env_version` 在生成链接时传，省略时为 `release`，联调用 `trial`（体验版），也可传 `develop`（开发版）。版本选择在微信外打开链接时生效。后台新增的虚拟支付通道使用现网签名（`env=0`）。用体验版付款会真实扣款。支付凭证过期后，由登录用户为原未支付订单重新获取链接。

### 小程序支付页

在小程序的 `app.json` 注册 `pages/pay/index`，发布或上传到要打开的小程序版本。页面的 `onLoad(options)` 保存 `options.order_no` 和 `options.payment_token`。共用页面时，带 `payment_token` 的订单走虚拟支付，只有 `order_no` 的订单继续走普通支付。虚拟支付凭证无效或过期时提示重新打开该订单的链接。用户点击虚拟支付按钮后调用下方函数。两个虚拟支付接口使用普通 JSON 请求，以支付凭证识别订单。

| 操作 | POST 路径 | 请求字段 | 使用返回值 |
| --- | --- | --- | --- |
| 获取拉起支付的参数 | `/api/payment/mini/virtual/prepay` | `order_no`、`payment_token`、本次 `wx.login()` 返回的 `code` | 从 `data` 取 `mode`、`signData`、`paySig`、`signature`，原样传给 `wx.requestVirtualPayment`。 |
| 小程序查询到账 | `/api/payment/mini/virtual/status` | `order_no`、`payment_token` | `data.status` 为 `pending`、`paid` 或 `closed`。 |

```javascript
const apiHost = 'https://你的域名'

function postVirtualPayment(endpoint, payload) {
  return new Promise((resolve, reject) => {
    wx.request({
      url: `${apiHost}/api/payment/mini/virtual/${endpoint}`,
      method: 'POST',
      header: { 'content-type': 'application/json' },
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

`signData` 是签名时使用的原样字符串。每次申请支付签名都重新调用 `wx.login()`。同一订单首次申请签名时绑定付款微信账号。收银台返回后查订单状态，`paid` 时显示会员已开通，`pending` 时显示「正在确认支付」并每隔几秒查一次，`closed` 时允许重新下单。App 回到前台时按同一个 `order_no` 查询。前端每次只发起一笔支付请求。

### 真机验收

1. 用支持 `mini_virtual` 的 App 和测试账号下一个新订单，记下 `order_no` 及测试账号原来的会员到期时间。用 `env_version: "trial"` 生成链接，从 App 在真机打开体验版，完成一笔已发布的会员商品支付。
2. 收银台返回后，小程序每隔几秒用原订单的 `order_no` 和 `payment_token` 查到账。看到 `data.status = "paid"` 后回到 App，用同一个订单号查到 `data.pay_status = "paid"`。在应用后台核对原会员订单的支付状态和金额，并刷新测试账号会员信息，确认有效期只延长一次。
3. 验证微信主动通知时，全程保留同一个订单号，先观察支付签名生成后的前五分钟。这段时间自动查单尚未开始。核对服务端收到微信对通知地址的 `POST`，同一笔会员订单随即变为已支付。微信发送 `xpay_goods_deliver_notify`，后端验签并核对订单后更新状态、开通会员。同一订单收到重复通知时只开通一次。
4. 已扣款仍显示待确认时，先查是哪一步出错。微信保存配置时校验不过，就核对公网 HTTPS 地址、AppID 和 Token。服务端按 AppID 记录「微信虚拟支付通知配置未找到」和「微信虚拟支付通知校验失败」，验签解密后的失败记录「微信虚拟支付通知到账失败」，可以按订单号查看原因和微信通知里的金额（分）。自动兜底从生成支付签名五分钟后开始检查。需立即补查时，可用 `php artisan wechat-virtual-pay:reconcile --order=实际订单号`，并复查原订单和会员权益。
