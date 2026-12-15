<?php

namespace App\Models;

use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;

/**
 * 友盟 OpenAPI 拉回的日统计。
 *
 * market_channel 为空是应用合计。渠道行来自 getChannelData，不能加总后当作应用合计。
 *
 * @property int $id
 * @property Carbon|string $stat_date
 * @property int $app_id
 * @property string $market_channel
 * @property int $new_users
 * @property int $active_users
 * @property int $launches
 * @property int $total_users
 * @property Carbon|null $synced_at
 */
class UmengDailyStat extends BaseModel
{
    protected $table = 'umeng_daily_stats';

    public $timestamps = false;

    protected $fillable = [
        'stat_date',
        'app_id',
        'market_channel',
        'new_users',
        'active_users',
        'launches',
        'total_users',
        'synced_at',
    ];

    protected $casts = [
        'stat_date' => 'date',
        'app_id' => 'int',
        'new_users' => 'int',
        'active_users' => 'int',
        'launches' => 'int',
        'total_users' => 'int',
        'synced_at' => 'datetime',
    ];

    public function scopeForReport(Builder $query, Carbon $start, Carbon $end, ?string $marketChannel): Builder
    {
        $query->whereBetween('stat_date', [$start->toDateString(), $end->toDateString()]);

        return match ($marketChannel) {
            null => $query->where('market_channel', '<>', ''),
            '' => $query->where('market_channel', ''),
            default => $query->whereIn('market_channel', SystemApp::marketChannelAliases($marketChannel)),
        };
    }
}
