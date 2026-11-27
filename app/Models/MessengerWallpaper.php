<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class MessengerWallpaper extends Model
{
    protected $fillable = [
        'user_id',
        'path',
        'url',
        'thumb_url',
        'mime',
        'size',
        'width',
        'height',
    ];

    protected $casts = [
        'size' => 'integer',
        'width' => 'integer',
        'height' => 'integer',
    ];

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function proxyImageUrl(): string
    {
        return url('/api/messenger/wallpapers/'.$this->id.'/image');
    }

    public function proxyThumbUrl(): string
    {
        return url('/api/messenger/wallpapers/'.$this->id.'/thumb');
    }

    public function toApiArray(): array
    {
        return [
            'id' => $this->id,
            'url' => $this->proxyImageUrl(),
            'thumb_url' => $this->thumb_url ? $this->proxyThumbUrl() : $this->proxyImageUrl(),
            'mime' => $this->mime,
            'size' => $this->size,
            'width' => $this->width,
            'height' => $this->height,
            'created_at' => optional($this->created_at)?->toIso8601String(),
        ];
    }
}
