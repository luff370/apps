# 小程序支付页操作说明

## 单次会员的微信虚拟支付

App 识别 `wechat + mini_virtual` 后，用原会员列表的商品 `id` 下单，再请求 `POST /api/payment/mini/url-link`。真机联调传 `order_no` 和 `env_version: "trial"`，从 App 打开返回的 `data.url_link`。体验版需要包含 `pages/pay/index`，测试微信账号需要体验权限。虚拟支付使用现网道具，付款会真实扣款。

1. 支付页在 `onLoad` 保存 `options.order_no` 和 `options.payment_token`。
2. 用户点击付款时，调用 `wx.login()` 取得新的 `code`。向 `POST /api/payment/mini/virtual/prepay` 提交 `order_no`、`payment_token` 和 `code`。将返回的 `mode`、`signData`、`paySig`、`signature` 原样传给 `wx.requestVirtualPayment`。
3. 收银台返回后，向 `POST /api/payment/mini/virtual/status` 提交 `order_no` 和 `payment_token`。`data.status` 为 `pending` 时显示「正在确认支付」并每隔几秒查询，直到返回 `paid` 或 `closed`。App 回到前台可用同一个订单号查询 `POST /api/payment/order/status`，得到 `data.pay_status = "paid"` 后刷新会员信息。

用新订单测试微信异步通知时，在生成支付签名后的前五分钟核对通知 `POST`、原会员订单状态和会员到期时间。这段时间自动兜底查单尚未开始。后台支付通道、微信「道具发货通知」填写方式和小程序调用示例见[微信虚拟支付对接与验收](wechat-mini-pay.md#单次会员的微信虚拟支付)。

## 共用支付页

两种支付共用 `pages/pay/index` 时，后端生成的虚拟支付链接带 `order_no` 和 `payment_token`，已有普通支付链接只带 `order_no`。页面在 `onLoad` 读取参数，在用户点击付款时按下面的规则调用接口。

| 页面参数 | 付款方式 |
| --- | --- |
| 有 `order_no` 和 `payment_token` | `/api/payment/mini/virtual/prepay` → `wx.requestVirtualPayment` → `/api/payment/mini/virtual/status` |
| 有 `order_no`，链接里没有 `payment_token` 字段 | 原 `/api/payment/mini/prepay` → `wx.requestPayment`，App 继续用原接口查到账 |
| 缺少 `order_no`，或链接带了空的 `payment_token` | 禁用付款按钮，提示从 App 重新打开支付链接 |

将下面两个方法合并到现有 `Page`。把原普通支付按钮回调改名为 `payOrdinary`，由它继续执行原付款逻辑。`payVirtual` 调用虚拟支付示例里的 `payVirtualOrder`，处理返回的状态和错误提示。两条分支各自沿用 `paying` 锁定付款按钮。

```javascript
onLoad(options) {
  const orderNo = options.order_no || ''
  const paymentToken = options.payment_token || ''
  const isVirtual = Object.prototype.hasOwnProperty.call(options, 'payment_token')
  const canPay = Boolean(orderNo && (!isVirtual || paymentToken))

  this.setData({
    orderNo,
    paymentToken,
    isVirtual,
    canPay,
    message: canPay ? '' : '请从 App 重新打开支付链接'
  })
},

onPay() {
  const { orderNo, paymentToken, isVirtual, canPay, paying } = this.data
  if (!canPay || paying) return

  if (isVirtual) {
    return this.payVirtual(orderNo, paymentToken)
  }

  return this.payOrdinary()
}
```

按钮可用 `disabled="{{!canPay || paying}}"`。虚拟支付凭证过期或校验失败时，提示用户回到 App 为原订单重新生成链接，继续走虚拟支付分支。后台的「支持版本」填写和验证方式见[支持版本怎么填](wechat-mini-pay.md#支持版本怎么填)。

## 普通小程序支付

App 拿到的链接会打开小程序页面 `pages/pay/index`，并带上参数 `order_no`。这一页负责向用户收这笔订单的款。会员是否到账由服务端处理微信回调，页面上的支付成功只表示收银台完成。

接口业务结果看响应体里的 `status`，不要只看 HTTP 状态码。`status` 为 `200` 表示成功，失败时为 `400`，原因在 `msg`。

```json
{ "status": 200, "msg": "success", "data": {} }
```

这个接口不带 App 的 Device-Env，也不带登录 token。

### 1. 准备页面

在小程序工程里新增页面，路径必须是 `pages/pay/index`。`app.json` 里注册：

```json
{
  "pages": [
    "pages/pay/index"
  ]
}
```

微信公众平台把接口域名配进「开发管理 → 开发设置 → 服务器域名 → request 合法域名」，例如 `https://你的接口域名`。只配开发者工具的不校验域名，真机和线上版本仍然会拦截。

页面要出现在已经发布的线上版本里。开发者工具里能打开、但还没发版时，生成链接会失败。

### 2. 页面打开时做什么

`onLoad` 只保存订单号，不要在这里调支付。

URL Link 的 query 会进到页面参数。订单号在 `options.order_no`。

```javascript
Page({
  data: {
    orderNo: '',
    amount: '',
    paying: false,
    message: ''
  },

  onLoad(options) {
    const orderNo = options.order_no || ''
    this.setData({
      orderNo,
      message: orderNo ? '' : '缺少订单号，请从 App 重新发起支付'
    })
  }
})
```

没有 `order_no` 时隐藏支付按钮，提示用户回到 App 重新发起。

### 3. 用户点击后再支付

`wx.requestPayment` 要放在按钮的点击回调里。放在 `onLoad` 里自动拉起，会被微信拒绝。

按钮：

```xml
<view class="page">
  <view class="amount" wx:if="{{amount}}">应付 {{amount}} 元</view>
  <view class="message" wx:if="{{message}}">{{message}}</view>
  <button
    wx:if="{{orderNo}}"
    type="primary"
    loading="{{paying}}"
    disabled="{{paying}}"
    bindtap="onPay"
  >立即支付</button>
</view>
```

点击后按这个顺序做，每一步都等上一步成功：

1. `wx.login()` 拿到一次性 `code`。
2. `POST /api/payment/mini/prepay`，提交 `order_no` 和 `code`。
3. 用返回的参数调用 `wx.requestPayment`。

`code` 只能用一次。预下单失败、用户取消支付、需要再付一次，都要重新 `wx.login()`，不能复用上一次的 `code`。

```javascript
onPay() {
  if (!this.data.orderNo || this.data.paying) {
    return
  }
  this.setData({ paying: true, message: '' })

  wx.login({
    success: (loginRes) => {
      if (!loginRes.code) {
        this.fail('微信登录失败，请重试')
        return
      }
      this.prepay(loginRes.code)
    },
    fail: () => this.fail('微信登录失败，请重试')
  })
},

prepay(code) {
  wx.request({
    url: 'https://你的接口域名/api/payment/mini/prepay',
    method: 'POST',
    header: { 'Content-Type': 'application/json' },
    data: {
      order_no: this.data.orderNo,
      code
    },
    success: (res) => {
      const body = res.data || {}
      if (body.status !== 200 || !body.data) {
        this.fail(body.msg || '支付下单失败')
        return
      }
      this.setData({ amount: body.data.amount || '' })
      this.invokePay(body.data)
    },
    fail: () => this.fail('网络异常，请重试')
  })
},

invokePay(data) {
  wx.requestPayment({
    timeStamp: String(data.timeStamp),
    nonceStr: data.nonceStr,
    package: data.package,
    signType: data.signType || 'RSA',
    paySign: data.paySign,
    success: () => {
      this.setData({
        paying: false,
        message: '支付已提交，请返回 App 查看结果'
      })
    },
    fail: (err) => {
      const cancelled = String(err.errMsg || '').indexOf('cancel') !== -1
      this.fail(cancelled ? '已取消支付' : '支付未完成，请重试')
    }
  })
},

fail(message) {
  this.setData({ paying: false, message })
}
```

`timeStamp`、`nonceStr`、`package`、`signType`、`paySign` 按接口返回原样传入。`timeStamp` 用字符串。不要自己拼 `package`，也不要改签名。

### 4. 预下单接口

`POST /api/payment/mini/prepay`

```json
{
  "order_no": "202412030154001234",
  "code": "wx.login 返回的 code"
}
```

成功：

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

`amount` 是订单金额，单位元，用来展示。真正扣款金额由服务端按订单计算，页面不要另传金额。

失败时把 `msg` 直接显示给用户。常见文案：

| msg | 页面处理 |
| --- | --- |
| 订单不存在,请确认订单号是否正确 | 停止支付，提示从 App 重新下单 |
| 订单已支付，请勿重复支付 | 提示已支付，请返回 App |
| 登录 code 无效或已使用，请重新进入小程序 | 允许用户再次点击，点击时重新 `wx.login` |
| 微信登录过于频繁，请稍后再试 | 暂停按钮几秒后再让用户点 |
| 小程序支付未配置 AppID 或 AppSecret | 配置问题，把 `msg` 展示出来即可 |
| 微信商户密钥未配置 | 同上 |
| 微信商户证书未配置 | 同上 |
| 微信支付失败，请稍后重试 | 允许重新点击支付 |

### 5. 支付之后

`wx.requestPayment` 的 `success` 只表示用户在收银台完成了操作。页面提示「请返回 App 查看结果」，不要在小程序里把会员标成已开通。

用户点取消时，`fail` 的 `errMsg` 里会带 `cancel`。这时订单仍是未支付，按钮恢复可点，下次点击要重新登录拿新的 `code`。

App 回到前台后自己查询 `POST /api/payment/order/status`。小程序不需要查这个接口。
