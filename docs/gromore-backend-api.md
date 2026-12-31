# GroMore 后台可用接口整理

整理来源：登录后的穿山甲文档 `id=123`《聚合数据API接口文档》、`id=62`《聚合管理API接口文档》。接口整理日期 2026-12-31，接入状态核对日期 2027-01-01。内容按当时已打开的文档页面整理，供后台拉数开发使用。

当前后台要接的是 **GroMore 聚合报表拉数**。应用侧已有 `gromore_app_id`，收益落在 `app_ad_revenue_daily`。拉数命令是 `gromore:sync-revenue`，凭证读取 `GROMORE_USER_ID`、`GROMORE_ROLE_ID`、`GROMORE_SECURITY_KEY`。当前缺口见第 10 节。

凭证只放服务器环境变量，不要写进仓库、日志或对话。Security Key、Role ID、带签名的完整请求都不要提交。报表 Security Key 不要填进应用侧的 `gromore_app_key`。

## 1. 后台现在该用哪些接口

| 用途 | 文档 | 接口 | 后台是否需要 |
| --- | --- | --- | --- |
| 历史日报、收益校准 | `id=123` | `GET /union_media/open/api/mediation/get_daily_income_report_data` | 需要 |
| 当日收益、小时更新 | `id=123` | `GET /union_media/open/api/v1/mediation/get_hour_report_data` | 需要 |
| 应用 / 广告位 / 瀑布流配置 | `id=62` | 聚合管理 API | 第一期不需要。已上线应用不必为查报表改配置 |
| 上传三方数据 | 公开帮助页 | `POST /union_media/open/api/mediation/upload_report_data` | 不需要。那是把联盟数据回传给 GroMore |

`id=123` 功能简介原文：GroMore数据API支持您通过API的方式拉取在GroMore的天级、小时级数据报表中的各个预估数据与API数据（支持的指标详情见末尾附录），支持使用不同的筛选条件进行查询拉取。注意事项：该API为GroMore数据拉取专用API，非穿山甲API。

`id=62` 写明：一站式变现的应用暂不支持使用聚合管理 API。管理接口覆盖应用、广告位、瀑布流等配置，和拉收益不是同一套。

Host：`https://www.csjplatform.com`

## 2. 公共鉴权

所有数据接口都要带验签参数。文档提供两套 Sign 方法，选一套即可。后台建议用方法一，自己生成 MD5。

### 2.1 方法一：本地 MD5

1. 客户端逻辑：
   - 去掉请求参数中 `sign` 字段和值为空的字段，比如：`sign_str=(k1=v1&k2=v2...kn=vn) + {xxx}`。其中，`k1、k2...kn` 的排序按照字典序排序，`xxx` 是 `security_key`。
   - 使用 MD5 哈希算法对第一步生成的 `sign_str` 进行签名，得到数字签名。`sign = MD5(sign_str)`
2. 服务端逻辑：
   - 在接到请求后会重复如上的第一、二步工作以得到当前请求期望的数字签名。
   - 用期望的数字签名和客户端发送过来的数字签名做比对，如果完全一致则认为该请求通过安全验证，否则直接拒绝该请求。

官方示例拼出来的原文形态：

```text
current_time=2022-01-06 16:10:54&role_id=459&sign_type=MD5&user_id=459&version=2.0
```

实际请求还要把业务参数一起参与排序签名。空值参数不要放进签名串。服务端会按同样规则重算签名，不一致则拒绝。

### 2.2 方法二

走 `requestOpenApi` 通用鉴权，见穿山甲 API 通用鉴权方法说明。以上两个 Sign 方法，同步运行，开发者根据需要选择其一即可。后台不必用这套。

### 2.3 验签参数

所有请求都必须带上这些字段，用来保证用户能安全地请求接口。

| 字段 | 类型 | 必填 | 说明 |
| --- | --- | --- | --- |
| `user_id` | integer | 是 | 媒体账号 ID。对应账号必须存在且状态为“运行中” |
| `role_id` | integer | 是 | 子账号 ID。对应子账号必须存在且从属于主账号，并且需要主账户在平台“角色管理”中选择角色后点击“数据”，配置“查看全部数据”权限，否则子账号无权限查看 `ecpm`、`revenue` 等财务相关数据 |
| `current_time` | string | 小时级必填 | 当前时间（秒级），小时级报表的时间戳。请求提交时间的三分钟内小时级报表必须 |
| `timestamp` | integer | 天级必填 | 时间戳（秒），天级报表的时间戳。请求提交时间的三分钟内天级报表必须。文档标注原字段名为 `current_time` |
| `sign_type` | string | 是 | 哈希算法（取值 MD5）。只能使用已支持的算法（MD5） |
| `version` | string | 是 | API 版本号。固定版本号：`2.0` |
| `sign` | string | 是 | 通过指定验签算法生成的签名，用于校验 token。存在且不为空，使用指定算法验签签名，用于校验 token |

注意：小时级和天级的时间字段不一样。小时级用 `current_time` 字符串，天级用 `timestamp` 秒级时间戳。不要混用。

### 2.4 业务返回状态码

| 状态码 | 含义 |
| --- | --- |
| 100 | 成功 |
| 101 | 身份验证失败 |
| 102 | 无效的 userid |
| 107 | 无访问权限 |
| 108 | 服务异常 |
| 114 | 日期跨度不符合规则 |
| 115 | 参数错误 |
| 116 | 服务内部错误 |
| 117 | 子账户没有 siteid |
| 118 | 没有 ecpm 和 revenue 查看权限 |
| 119 | 子账户没有指定的该 siteid |

成功判断以 `code=100` 为准。小时级、天级响应示例里 `code` 都是字符串 `"100"`。

## 3. 小时级数据报表

接口说明：小时粒度的数据报告 API 将帮助媒体开发者及时监测广告收益在不同广告平台的变化，来及时调整对于不同广告平台的选择、配置和策略。仅返回用于穿山甲聚合内的流量的数据。

- Path：`/union_media/open/api/v1/mediation/get_hour_report_data`
- Method：`GET`
- 时效性：小时级数据的时效性期望最多延迟 2 小时

### 3.1 请求参数

| 字段 | 类型 | 必填 | 说明 | 示例 |
| --- | --- | --- | --- | --- |
| `dimensions` | string | 否 | 分组维度，逗号分隔 | `site_id,adunittype,adunit_id` |
| `user_id` | long | 是 | 用户 ID | |
| `role_id` | long | 是 | 子账户 ID。不可以为 0。若设置为和 `user_id` 一致，则默认查询主账户数据 | |
| `metric` | string | 否 | 查询的指标字段，逗号分隔。字段名是 `metric`，不是 `metrics` | `waterfall_req_cnt,waterfall_send_cnt` |
| `site_ids` | string | 否 | 根据 AppId 进行过滤，逗号分隔 | `123456,654321` |
| `adunittype` | string | 否 | 根据广告类型做过滤 | `1,2,3,4,5,6,7,10` |
| `adunit_ids` | string | 否 | 根据广告位 ID 做过滤 | `123,456,789` |
| `network` | string | 否 | 根据 adn 做过滤 | `1,2,3,4,5` |
| `code_ids` | string | 否 | 根据代码位 id 做过滤 | `123456,654321` |
| `os` | string | 否 | 根据系统类型做过滤，`ios` 或者 `android` | `android` |
| `start_time` | string | 是 | 开始时间，格式 `0000-00-00 00:00:00`。目前仅仅支持整小时，否则系统会给出错误提示 | `2020-10-21 12:00:00` |
| `end_time` | string | 是 | 结束时间，格式 `0000-00-00 00:00:00`。目前仅仅支持整小时，否则系统会给出错误提示 | `2020-10-21 13:00:00` |
| `current_time` | string | 是 | 当前时间，格式 `0000-00-00 00:00:00`。精确到秒 | |
| `offset` | int | 否 | 偏移数，代表从第几条数据开始，默认为 0 | `0` |
| `limit` | int | 否 | 每次拉取数据的大条数，默认是 100，可选 `[1,5000]`，最大支持 5000 | `100` |
| `version` | string | 是 | 当前仅仅支持 `2.0` | `2.0` |
| `sign_type` | string | 是 | 仅仅支持 `MD5` | `MD5` |
| `sign` | string | 是 | 接口鉴权使用 MD5 加密后字符串（32 位小写） | |
| `time_zone` | int | 否 | `8` or `0`，默认 8 | |
| `segment` | string | 否 | 流量分组 ID，需要查询需要带上流量分组 ID | |
| `app_version` | string | 否 | 应用版本 | |
| `channel` | string | 否 | 渠道 ID | |

小时级 `dimensions` 可选值：

| 值 | 含义 |
| --- | --- |
| `site_id` | 应用 App |
| `adunittype` | 广告样式 Ad format |
| `adunit_id` | 广告位 Ad unit |
| `network` | 广告网络 Ad network |
| `code_id` | 代码位 ID |
| `os` | 平台 Platform Android iOS |
| `sdk_version` | 聚合 SDK 版本 |
| `segment` | 流量分组 |
| `site_version` | 应用版本 |
| `channel` | 渠道 |

小时级 `metric` 可选值：

| 字段 | 含义 |
| --- | --- |
| `waterfall_req_cnt` | 流量请求 |
| `waterfall_send_cnt` | 流量返回 |
| `waterfall_sr` | 流量填充率 |
| `req_cnt` | 广告请求 |
| `ret_cnt` | 广告返回 |
| `fill_rate` | 广告填充率 |
| `imp_cnt` | 展示次数 |
| `ssr` | 展示率 |
| `clk_cnt` | 点击次数 |
| `clk_rate` | 点击率 |
| `ecpm` | 预估 eCPM |
| `revenue` | 预估收益 |
| `api_ecpm` | 预估 EcpmApi（仅穿山甲） |
| `api_revenue` | 预估收益 Api（仅穿山甲） |
| `api_imp_cnt` | 预估展示 Api（仅穿山甲） |
| `api_req_cnt` | api 请求数量 |
| `api_ret_cnt` | api 返回数量 |
| `api_clk_cnt` | api 点击数量 |
| `api_ssr` | 流量展示率 |
| `api_fill_rate` | api 填充率 |
| `api_click_rate` | api 点击率 |

默认仅返回：`req_cnt, ret_cnt, fill_rate, imp_cnt, clk_cnt, clk_rate`。

注意：

1. `waterfall_req_cnt`、`waterfall_send_cnt`、`waterfall_sr` 不支持 `network` 和 `code_id` 分组过滤粒度。存在上述条件时，`waterfall_req_cnt`、`waterfall_send_cnt`、`waterfall_sr` 均不返回。
2. `api_ecpm` 预估 EcpmApi、`api_revenue` 预估收益 Api 和 `api_imp_cnt` 预估展示 Api 三个指标只支持穿山甲代码位进行查询。当进行 API 数据查询时需确保传入的 `dimensions` 字段仅包含 `site_id`、`network`、`code_id` 和 `os`，否则不返回 API 数据。

### 3.2 响应

```json
{
  "code": "100",
  "message": "",
  "data": {
    "reportlist": [],
    "summary": {},
    "currency": "cny",
    "total": 3
  }
}
```

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `code` | integer | 业务状态码 |
| `message` | string | 状态码描述 |
| `data` | MediationIncomeReportData | 详细的数据 |

`MediationIncomeReportData`：

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `reportlist` | MediationIncomeReportItem[] | 报告数据 |
| `summary` | MediationIncomeReportItem | 数据总指标 |
| `currency` | string | 货币类型，`cny` 或 `usd` |
| `total` | integer | 符合条件的数据总条数 |

小时级响应明细表已捕获字段：

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `waterfall_req_cnt` | String | 流量请求 |
| `waterfall_send_cnt` | String | 流量返回 |
| `waterfall_sr` | String | 流量填充率 |
| `req_cnt` | String | 广告请求 |
| `ret_cnt` | String | 广告返回 |
| `fill_rate` | String | 广告填充率 |
| `imp_cnt` | String | 展示次数 |
| `clk_cnt` | String | 点击次数 |
| `clk_rate` | String | 点击率 |
| `ecpm` | String | 预估ecpm |
| `revenue` | String | 预估收益 |
| `start_date` | String | `'0000-00-00 00'` 代表该小时的开始 |
| `end_date` | String | `'0000-00-00 00'` 代表该小时的结束 |
| `code_id` | String | 代码位ID |
| `os` | String | ios/android |
| `network` | String | adn。1 穿山甲、3 优量汇、5 百度、7 快手、8 sigmob、10 GM ADX |
| `adunit_id` | String | 广告位id |
| `adunittype` | String | 广告类型 |
| `site_id` | String | AppId |
| `api_ecpm` | String | 预估EcpmApi |
| `api_revenue` | String | 预估收益Api |
| `api_imp_cnt` | String | 预估展示Api |

响应示例里 `start_date` / `end_date` 也会写成 `2020-12-19 00` 这种整点小时。

分页用 `offset` + `limit`，用返回的 `total` 判断是否拉完。

## 4. 天级数据报表

- Path：`/union_media/open/api/mediation/get_daily_income_report_data`
- Method：`GET`

### 4.1 请求参数

| 字段 | 类型 | 必填 | 说明 | 示例 |
| --- | --- | --- | --- | --- |
| `dimensions` | string | 否 | 分组维度，逗号分隔 | `site_id,ad_unit_type,ad_unit_id` |
| `user_id` | long | 是 | 用户 ID | |
| `role_id` | long | 是 | 子账户 ID。不可以为 0。若设置为和 `user_id` 一致，则默认查询主账户数据 | |
| `metrics` | string | 否 | 查询的指标字段。字段名是 `metrics`，原 `metric` | `waterfall_req_cnt,waterfall_send_cnt` |
| `timestamp` | int | 是 | 当前时间的时间戳，秒。原 `current_time` | `1095379200` |
| `site_ids` | string | 否 | 根据 AppId 进行过滤 | `5145943,5143918` |
| `ad_unit_types` | int | 否 | 根据广告类型做过滤 | `1,2,3,4,5` |
| `code_ids` | string | 否 | 根据代码位 ID 进行过滤 | `123456,654321` |
| `ad_unit_ids` | string | 否 | 根据广告位 id 做过滤 | `8013` |
| `os` | string | 否 | 系统类型，`ios` 或 `android`。默认展示全部 os 类型；若增加筛选只能单选 | `android` |
| `network` | string | 否 | 根据 adn 做过滤。默认全部 adn 数据返回 | `1,2,3` |
| `sign` | string | 是 | 接口鉴权使用 MD5 加密后字符串（32 位小写） | |
| `sign_type` | string | 是 | 固定 `MD5` | `MD5` |
| `start_date` | string | 是 | 开始时间，`YYYY-MM-DD`。开始日期到结束日期的跨度小于 1 天将展示当天数据。不能早于当前日期的 12 个月，时间跨度不可超过 1 个月 | `2020-10-10` |
| `end_date` | string | 是 | 截止时间，`YYYY-MM-DD`。跨度小于 1 天将展示当天数据 | `2020-10-10` |
| `limit` | int | 否 | 每次拉取数据的大条数，默认是 100，可选 `[1,5000]`，最大支持 5000 | `10` |
| `offset` | int | 否 | 偏移数，代表从第几条数据开始，默认为 0（是否要把偏移数做成分页形式） | `0` |
| `version` | string | 是 | 鉴权方式版本号，目前为 `2.0` | `2.0` |
| `segment` | string | 否 | 流量分组信息 | |
| `site_version` | string | 否 | 应用版本 | |
| `sdk_version` | string | 否 | sdk 版本 | |
| `user_type` | string | 否 | 用户类型 | |
| `channel` | string | 否 | 渠道信息 | |
| `union_experiment_detail_type` | string | 否 | AB 分组信息，`1` A 组，`2` B 组，不传默认取 A 组和 B 组 | |

天级 `dimensions` 可选值：

| 值 | 含义 |
| --- | --- |
| `date` | 时间 |
| `site_id` | 应用 App |
| `ad_unit_type` | 广告样式 Ad format |
| `ad_unit_id` | 广告位 Ad unit |
| `network` | 广告网络 Ad network |
| `code_id` | 代码位 ID |
| `segment` | 流量分组 |
| `sdk_version` | sdk 版本 |
| `site_version` | 应用版本 |
| `channel` | 渠道版本 |
| `user_type` | 用户类型 |
| `ab_experiment_info` | AB 分组信息 |

默认维度：`date,site_id,ad_unit_type,ad_unit_id,network`。

天级 `metrics` 可选值：

| 字段 | 含义 |
| --- | --- |
| `waterfall_req_cnt` | 流量请求 |
| `waterfall_send_cnt` | 流量返回 |
| `waterfall_sr` | 流量填充率 |
| `req_cnt` | 广告请求 |
| `ret_cnt` | 广告返回 |
| `fill_rate` | 广告填充率 |
| `imp_cnt` | 展示次数 |
| `ssr` | 展示率 |
| `clk_cnt` | 点击次数 |
| `clk_rate` | 点击率 |
| `ecpm` | 预估 eCPM |
| `revenue` | 预估收益 |
| `api_ecpm` | 预估 EcpmApi |
| `api_revenue` | 预估收益 Api |
| `api_imp_cnt` | 预估展示 Api |
| `api_req_cnt` | 广告请求 api |
| `api_ret_cnt` | 广告返回 api |
| `api_clk_cnt` | 点击 api |
| `api_show_gap_rate` | 展示 gap 率 |
| `api_click_gap_rate` | 点击 gap 率 |
| `api_ssr` | 展示率 api |
| `api_fill_rate` | 填充率 api |
| `dau` | 日均活跃用户数 |
| `arpdau` | 日活跃用户的平均收益 |
| `ipu` | 人均展示数量 |
| `api_arpdau` | api 日活跃用户的平均收益 |
| `api_ipu` | api 人均展示数量 |

默认仅返回：`req_cnt,imp_cnt,ret_cnt,clk_cnt,ecpm,revenue,api_req_cnt,api_ret_cnt,api_clk_cnt,api_ecpm,api_revenue`。

注意：

1. `waterfall_req_cnt`、`waterfall_send_cnt`、`waterfall_sr` 三个字段不支持 `network` 和 `code_id` 维度。
2. API 相关字段需要在穿山甲聚合平台配置广告网络后才会返回数据，且 API 相关字段不支持当天（小时粒度）查询。
3. 若调用方为子账户，则需要主账户在平台“角色管理”中选择角色后点击“数据”，配置“查看全部数据”权限，否则子账号无权查看 `ecpm`、`revenue` 等财务相关数据。
4. 【今天】的数据需要与【今天以前】的数据分开查询。假设今天是 2021-03-01，则今天的数据需要通过 `start_date=2021-03-01&end_date=2021-03-01` 来查询。如果查询的 `start_date` 早于今天，如 `start_date=2021-02-20&end_date=2021-03-01`，则将只会返回 2021-02-20 到 2021-02-28 的数据，不会返回 2021-03-01 的数据。

### 4.2 响应

```json
{
  "message": "",
  "code": "100",
  "data": {
    "has_next": 0,
    "currency": "cny",
    "total": 2,
    "report_list": [
      {
        "site_id": "123456",
        "ret_cnt": "1194992",
        "req_cnt": "7085929"
      }
    ]
  }
}
```

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `code` | string | 状态码 |
| `message` | string | 错误码描述 |
| `data` | MediationIncomeReportData | 详细的数据 |

`MediationIncomeReportData`：

| 字段 | 类型 | 说明 |
| --- | --- | --- |
| `report_list` | MediationIncomeReportItem[] | 报告数据。天级是 `report_list`，小时级是 `reportlist` |
| `total` | int | 符合条件的数据总条数 |
| `has_next` | int | 在当前 offset 和 limit 限制下，是否还存在未拉取的数据。`1` 有，`0` 无 |
| `currency` | string | 货币类型 |

天级响应明细表已捕获字段：`waterfall_req_cnt`、`waterfall_send_cnt`、`waterfall_sr`、`req_cnt`、`ret_cnt`、`fill_rate`、`imp_cnt`、`media_m_ssr`（展示率）、`clk_cnt`、`clk_rate`、`ecpm`（预估 eCPM，单位 ¥）、`revenue`、`start_date`（`'0000-00-00'` 代表该日的开始）、`end_date`（`'0000-00-00'` 代表该日的结束）、`code_id`、`os`、`network`、`ad_unit_id`、`ad_unit_type`、`site_id`、`api_ecpm`、`api_revenue`、`api_imp_cnt`、`api_req_cnt`、`api_ret_cnt`、`api_clk_cnt`、`api_show_gap_rate`、`api_click_gap_rate`。表格在 `api_click_gap_rate` 之后被截断，后续字段以请求的 `dimensions` / `metrics` 为准。

分页优先看 `has_next`，同时用 `offset` + `limit` 继续拉。

## 5. 枚举

广告类型：

| 值 | 含义 |
| --- | --- |
| 1 | 信息流 |
| 2 | banner |
| 3 | 开屏 |
| 4 | 插屏 |
| 5 | 激励视频 |
| 6 | 全屏视频 |
| 7 | Draw 信息流 |
| 10 | 插全屏 |

广告网络：

| 值 | 含义 |
| --- | --- |
| 1 | 穿山甲 |
| 3 | 优量汇 |
| 5 | 百度 |
| 7 | 快手 |
| 8 | Sigmob |
| 10 | GM ADX |

小时级、天级文档表格列出的网络枚举一致。小时级 `network` 过滤示例写成 `1,2,3,4,5`。

## 6. 小时级和天级不要混用的字段

| 项目 | 小时级 | 天级 |
| --- | --- | --- |
| 时间字段 | `current_time`，秒级字符串 | `timestamp`，unix 秒 |
| 查询区间 | `start_time` / `end_time`，必须整小时 | `start_date` / `end_date`，`YYYY-MM-DD` |
| 指标参数名 | `metric` | `metrics` |
| 广告类型过滤 | `adunittype` | `ad_unit_types` |
| 广告位过滤 | `adunit_ids` | `ad_unit_ids` |
| 广告类型维度 | `adunittype` | `ad_unit_type` |
| 广告位维度 | `adunit_id` | `ad_unit_id` |
| 应用版本过滤 | `app_version` | `site_version` |
| 响应列表 | `data.reportlist` | `data.report_list` |
| 分页结束判断 | `total` | `has_next` + `total` |
| 时区参数 | `time_zone`，`8` 或 `0` | 本次整理的请求表未列出 |

## 7. 和当前后台字段的对应关系

后台日报表现在是按 `date + app_id + platform + slot_id` 落库。GroMore 拉数建议：

| 后台字段 | 建议来源 |
| --- | --- |
| `app_id` | 用返回的 `site_id` 对 `gromore_app_id` |
| `platform` | 固定 `gromore`，或按 `network` 拆到穿山甲 / 优量汇 / 快手等 |
| `slot_id` / `slot_name` | `adunit_id` / `ad_unit_id`，或代码位 `code_id` |
| `ad_type` | `adunittype` / `ad_unit_type` |
| `request_count` | `req_cnt`。应用层请求量不要把各网络请求次数直接相加 |
| `success_count` | `ret_cnt` |
| `show_count` | `imp_cnt` |
| `click_count` | `clk_cnt` |
| `ad_revenue` | `api_revenue` 大于 0 时用联盟回传收益，否则回退预估 `revenue`。同一笔只计一次 |

建议同步节奏，与现有交接指南一致：

1. 每小时拉当天小时级预估，维度至少带 `site_id`。
2. 次日拉天级日报，维度建议 `date,site_id,network`。
3. API 相关字段不支持当天小时粒度查询，前日再核对一次。
4. 天级查询不要把“今天”和“今天以前”放进同一次请求。
5. 子账号要先确认有 `ecpm`、`revenue` 查看权限，否则会返回 118 / 119。

## 8. 签名示例（PHP）

```php
function gromoreSign(array $params, string $securityKey): string
{
    unset($params['sign']);
    $params = array_filter($params, static fn ($value) => $value !== '' && $value !== null);
    ksort($params);

    $pairs = [];
    foreach ($params as $key => $value) {
        $pairs[] = $key . '=' . $value;
    }

    return md5(implode('&', $pairs) . $securityKey);
}
```

小时级请求把 `current_time` 放进签名；天级请求把 `timestamp` 放进签名。`security_key` 只参与签名，不要作为请求参数发出去。

## 9. 管理 API 说明

`id=62` 是配置接口。文档注意：一站式变现的应用暂不支持使用聚合管理 API 接口文档。当前目录包括：

- 应用管理：应用创建、应用更新、添加应用到聚合、查询聚合应用、查询应用聚合配置、新增/更新应用聚合配置、更新应用聚合配置、删除应用聚合配置
- 广告位管理：广告位的数据结构、批量创建、查询、更新广告位、删除广告位、瀑布流相关接口

第一期拉收益不依赖这些接口。应用映射继续用后台已有的 `gromore_app_id`。若后续要自动同步应用或广告位清单，再单独整理管理 API 的查询接口。

## 10. 当前完成情况和缺口

核对时间 2027-01-01 03:45。凭证只写配置名，不写具体值。

### 10.1 已完成

| 项目 | 状态 |
| --- | --- |
| 天级 / 小时级数据 API 文档、公共鉴权 | 已整理到本文 |
| 报表凭证 | 本地 `.env` 已配置 `GROMORE_USER_ID`、`GROMORE_ROLE_ID`、`GROMORE_SECURITY_KEY`。当前主账号下 Role ID 与 User ID 相同 |
| 拉数命令 `gromore:sync-revenue` | 已实现。今天走小时级，历史走天级 |
| 定时任务代码 | `Kernel` 已挂每小时同步，默认回补最近两天 |
| 营收报表「重新采集」 | 会立刻补拉指定日期和应用 |
| 首页排行、营收报表读数 | 已读 `app_ad_revenue_daily` |
| 真实试拉 | 天级、小时级接口都已返回成功。已写入 2026-12-25 至 2027-01-01 |
| 收益口径 | `api_revenue > 0` 时用联盟回传收益，否则回退预估 `revenue` |
| 服务层核对 | 营收报表能读到已映射应用收益。2027-01-01 手工补拉后，首页今日广告收入汇总为 `0.09`，排行第一是国际象棋单机-鸿蒙 |

当前已映射并已拉数的应用：

| 后台 APP ID | 应用名称 | GroMore 应用 ID |
| --- | --- | --- |
| 10016 | 违拍拍 | 5832000 |
| 10060 | 宫神星 | 5939812 |
| 10080 | 国际象棋单机-鸿蒙 | 5943966 |

已核对的服务层数字：

| 日期 | 违拍拍 | 宫神星 | 国际象棋单机-鸿蒙 | 说明 |
| --- | --- | --- | --- | --- |
| 2026-12-30 | 1.08 | 13.00 | 4.59 | 天级 API 收益已回传 |
| 2026-12-31 | 0.48 | 0.01 | 2.68 | 仍是预估收益，API 收益待回传 |
| 2027-01-01 03:45 | 0.00 | 0.00 | 0.09 | 小时级预估。宫神星当天暂无报表数据 |

2026-12-31 的日报状态是部分缺失，说明为「天级日报，预估收益，API收益待回传」。联盟回传齐全后，再跑一次同步即可改用 API 收益。

### 10.2 仍缺少

| 缺口 | 现状 | 补齐方式 |
| --- | --- | --- |
| 应用映射 | 89 个应用里只有 3 个填了 `gromore_app_id`，其余 86 个为空 | 在应用编辑页补 GroMore 应用 ID |
| 平台表映射 | `system_app_platforms.gromore_app_id` 全部为空 | 多端应用按系统分别填写。当前拉数会回退读取主表 |
| 账号下未匹配的 GroMore 应用 | 2026-12-30 报表还能看到 `5939808`、`5953661`，本地没有对应 `gromore_app_id` | 到 GroMore 应用管理核对这些应用 ID 属于哪个后台 APP |
| 验收样本 | 还没有一份导出的 GroMore 收益报表 | 导出同一天、同一应用的展示、点击、预估收益、收益 API、合计、时区、币种，和后台数字核对 |
| 昨天 API 收益 | 2026-12-31 的 `api_revenue` 仍是 0 | 次日或联盟回传后再同步一次 |
| 本机定时任务 | 代码已挂每小时同步。本机没有 crontab，也没有 `schedule:run` / `schedule:work` 进程 | 服务器配置每分钟执行 `php artisan schedule:run`，否则当天数据不会自动更新 |
| 后台页面核对 | 本地后台需要登录，目前只核对了服务层数字 | 登录后台后看首页排行和营收报表 |
| 网络拆分 | 当前按 GroMore 广告位落库，没有按穿山甲 / 优量汇等 network 拆开 | 若报表要看分网络收益，再补 `network` 维度，并避免和 GroMore 合计重复相加 |

营收报表示例日期 2026-12-30 里，随手拍1、全能调音器-iOS、复学宝典-iOS、小喵补光灯都还没有 GroMore 应用 ID。这些应用不会进入拉数，页面上会继续显示广告收益 `¥0.00` 或「该 APP 未配置广告商」。

### 10.3 文档整理时仍未完整捕获的内容

这些不影响先接日报，但后续核对字段时要知道边界：

- 天级响应明细表在 `api_click_gap_rate` 之后被截断，后续字段以请求的 `dimensions` / `metrics` 为准。
- 小时级官方文档里，单次查询允许的最大时间跨度没有完整捕获。当前实现按天拉取，今天从 `00:00:00` 拉到下一整点。
- 天级请求表本次整理未列出 `time_zone`。
- `id=62` 管理 API 只整理了目录，正文接口未展开。第一期拉收益不依赖这些接口。

### 10.4 日常补数

1. 手工补拉：`php artisan gromore:sync-revenue --start=2026-12-31 --end=2027-01-01`
2. 单应用补拉：加上 `--app=10016`
3. 营收报表点「重新采集」会补拉该日该应用
4. 其余应用补上 GroMore 应用 ID 后，再扩大同步范围
5. 服务器需要持续跑 `php artisan schedule:run`，当天小时数据和昨天 API 收益才会自动回补
