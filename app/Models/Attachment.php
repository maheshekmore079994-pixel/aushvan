<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Facades\URL;

/** One uploaded file that belongs to a product, purchase or prescription. Rows are added and removed, never edited. */
#[Fillable([
    'store_id', 'kind', 'owner_type', 'owner_id', 'path', 'thumb_path', 'mime', 'size_bytes', 'width', 'height',
    'original_name', 'user_id', 'created_at',
])]
class Attachment extends Model
{
    public const PRODUCT_PHOTO = 'product_photo';

    public const PURCHASE_INVOICE = 'purchase_invoice';

    public const PRESCRIPTION_PHOTO = 'prescription_photo';

    public const KINDS = [self::PRODUCT_PHOTO, self::PURCHASE_INVOICE, self::PRESCRIPTION_PHOTO];

    /** How long a link to the file stays valid. Lists re-create it on every load. */
    public const LINK_HOURS = 24;

    public $timestamps = false;

    protected function casts(): array
    {
        return ['created_at' => 'datetime', 'size_bytes' => 'integer', 'width' => 'integer', 'height' => 'integer'];
    }

    public function owner(): MorphTo
    {
        return $this->morphTo();
    }

    public function isImage(): bool
    {
        return str_starts_with($this->mime, 'image/');
    }

    /**
     * What a screen needs: a signed link that works in the browser (cookie or not) and inside the Android app,
     * where an <img> tag cannot carry the bearer token. The signature covers the id and the expiry only.
     *
     * @return array<string, mixed>
     */
    public function present(): array
    {
        $expires = now()->addHours(self::LINK_HOURS);

        return [
            'id' => $this->id,
            'kind' => $this->kind,
            'mime' => $this->mime,
            'is_image' => $this->isImage(),
            'size_bytes' => $this->size_bytes,
            'original_name' => $this->original_name,
            'url' => URL::temporarySignedRoute('files.show', $expires, ['attachment' => $this->id]),
            'thumb_url' => $this->thumb_path ? URL::temporarySignedRoute('files.show', $expires, ['attachment' => $this->id, 'thumb' => 1]) : null,
            'created_at' => $this->created_at->toIso8601String(),
        ];
    }
}
