<?php

namespace App\Dao\Order;

use App\Dao\BaseDao;
use App\Models\MemberOrder;
use App\Models\SystemApp;
use Illuminate\Database\Eloquent\Builder;

class MemberOrderDao extends BaseDao
{
    /**
     * @return string
     */
    public function setModel(): string
    {
        return MemberOrder::class;
    }

    public function search(array $where = []): Builder
    {
        $query = $this->newQuery();

        if (!empty($where['app_id'])) {
            $query->where('app_id', $where['app_id']);
        }

        $appIds = SystemApp::normalizeIds($where['app_ids'] ?? []);
        if ($appIds) {
            $query->whereIn('app_id', $appIds);
        }

        if (!empty($where['member_type'])) {
            $query->where('member_type', $where['member_type']);
        }

        if (!empty($where['pay_type'])) {
            $query->where('pay_type', $where['pay_type']);
        }

        if (isset($where['pay_status']) && $where['pay_status'] !== '') {
            if ($where['pay_status'] === 'refunded') {
                $query->where('refund_status', MemberOrder::REFUND_STATUS_REFUNDED);
            } elseif ($where['pay_status'] === 'partial_refunded') {
                $query->where('refund_status', MemberOrder::REFUND_STATUS_PARTIAL);
            } else {
                $query->where('pay_status', $where['pay_status']);
            }
        }

        if (!empty($where['member_status'])) {
            $query->where('member_status', $where['member_status']);
        }

        if (!empty($where['subscribe_status'])) {
            $query->where('subscribe_status', $where['subscribe_status']);
        }

        if (!empty($where['market_channel'])) {
            $query->whereIn('market_channel', SystemApp::marketChannelAliases((string) $where['market_channel']));
        }

        $version = trim((string) ($where['version'] ?? ''));
        if ($version !== '' && $version !== 'all') {
            $query->where('version', $version);
        }

        if (isset($where['is_repurchase']) && $where['is_repurchase'] !== '') {
            $keepsPayment = function ($order, string $table = '') {
                $prefix = $table === '' ? '' : $table . '.';
                $order->where($prefix . 'pay_status', MemberOrder::PAY_STATUS_PAID)
                    ->where($prefix . 'refund_status', '<>', MemberOrder::REFUND_STATUS_REFUNDED)
                    ->whereRaw($prefix . 'pay_price - COALESCE(' . $prefix . 'refund_price, 0) > 0');
            };
            $earlierPaid = function ($earlier) use ($keepsPayment) {
                $earlier->selectRaw('1')
                    ->from('member_orders as earlier')
                    ->whereColumn('earlier.user_id', 'member_orders.user_id')
                    ->tap(fn ($query) => $keepsPayment($query, 'earlier'))
                    ->where(function ($time) {
                        $time->whereColumn('earlier.pay_time', '<', 'member_orders.pay_time')
                            ->orWhere(function ($sameTime) {
                                $sameTime->whereColumn('earlier.pay_time', 'member_orders.pay_time')
                                    ->whereColumn('earlier.id', '<', 'member_orders.id');
                            });
                    });
            };
            if ((string) $where['is_repurchase'] === '1') {
                $query->tap(fn ($order) => $keepsPayment($order))->whereExists($earlierPaid);
            } else {
                $query->where(function (Builder $query) use ($earlierPaid) {
                    $query->where('pay_status', '<>', MemberOrder::PAY_STATUS_PAID)
                        ->orWhere('refund_status', MemberOrder::REFUND_STATUS_REFUNDED)
                        ->orWhereRaw('pay_price - COALESCE(refund_price, 0) <= 0')
                        ->orWhereNotExists($earlierPaid);
                });
            }
        }

        $keyword = trim((string) ($where['keyword'] ?? ''));
        if ($keyword !== '') {
            $query->where(function (Builder $query) use ($keyword) {
                $query->where('user_id', 'like', "{$keyword}%")
                    ->orWhere('order_no', 'like', "{$keyword}%")
                    ->orWhere('trade_no', 'like', "{$keyword}%")
                    ->orWhere('subscribe_product_id', 'like', "{$keyword}%")
                    ->orWhere('product_name', 'like', "{$keyword}%")
                    ->orWhere('version', 'like', "{$keyword}%")
                    ->orWhereHas('user', fn (Builder $user) => $user->where('account', 'like', "{$keyword}%"));
            });
        }

        if (!empty($where['time'])) {
            $query = $this->searchDate($query, 'created_at', $where['time']);
        }

        return $query;
    }
}
