<?php

namespace App\Models;

use App\Models\Concerns\BelongsToBusiness;
use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * One reminder / greeting produced for a customer (Halkhata). Append-only: the table's triggers refuse UPDATE and
 * DELETE, and the model refuses them first. Written only by App\Support\Halkhata\Halkhata::log().
 */
class CustomerMessage extends Model
{
    use BelongsToBusiness;

    public const UPDATED_AT = null;

    public const CHANNELS = ['wa_link', 'whatsapp_api', 'copied'];

    public const PURPOSES = ['reminder', 'birthday', 'anniversary'];

    protected $fillable = ['shop_id', 'business_id', 'party_id', 'purpose', 'channel', 'template_key', 'text', 'phone', 'status', 'provider_message_id', 'error', 'sent_by'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('customer_messages is append-only.'));
        static::deleting(fn () => throw new LogicException('customer_messages is append-only.'));
    }

    public function party()
    {
        return $this->belongsTo(Party::class);
    }

    public function sender()
    {
        return $this->belongsTo(User::class, 'sent_by');
    }
}
