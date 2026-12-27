<?php

namespace App\Http\Resources\Api\Attachment;

use App\Enums\AttachmentStorageEnum;
use Illuminate\Http\Resources\Json\JsonResource;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * A class defined attachment resource
 */
class AttachmentResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @param $request
     * @return array
     */
    public function toArray($request): array
    {
        return [
            'id' => $this->uuid,
            'url' => $this->resolveUrl(),
            // The file's real name as uploaded (the stored path is a random name).
            'name' => $this->meta('original_name') ?: basename((string) $this->path),
            'mime_type' => $this->meta('mime_type'),
            'size' => $this->meta('size'),
            'type' => $this->type,
            'document_type' => $this->document_type,
            'disk' => $this->disk,
            'created_at' => $this->created_at?->format('Y-m-d H:i:s'),
            'created_at_iso' => $this->created_at?->toIso8601String(),
        ];
    }

    /**
     * Resolve the attachment URL, falling back to a placeholder when
     * the configured storage (e.g. S3) is not available.
     *
     * @return string|null
     */
    private function meta(string $key): mixed
    {
        $meta = is_array($this->file_meta) ? $this->file_meta : json_decode((string) $this->file_meta, true);

        return is_array($meta) ? ($meta[$key] ?? null) : null;
    }

    private function resolveUrl(): ?string
    {
        try {
            if ($this->disk === AttachmentStorageEnum::S3->value) {
                if (empty(Config::get('filesystems.disks.s3.region'))) {
                    return asset('images/placeholder.svg');
                }

                return Storage::disk($this->disk)->temporaryUrl($this->path, now()->addHours(24));
            }

            return Storage::disk($this->disk)->url($this->path);
        } catch (Throwable $exception) {
            return asset('images/placeholder.svg');
        }
    }
}