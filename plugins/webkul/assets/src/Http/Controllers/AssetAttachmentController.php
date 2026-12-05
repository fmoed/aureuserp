<?php

namespace Webkul\Asset\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Webkul\Asset\Models\AssetMovement;
use Webkul\Asset\Models\CustodyDocument;

class AssetAttachmentController
{
    public function __invoke(Request $request, string $type, int $id, int $index): StreamedResponse
    {
        $record = match ($type) {
            'document' => CustodyDocument::query()->findOrFail($id),
            'movement' => AssetMovement::query()->findOrFail($id),
            default    => abort(404),
        };

        abort_unless((bool) $request->user()?->can('view', $record), 403);

        $attachments = array_values(array_filter((array) ($record->attachments ?? []), fn ($item): bool => filled($item)));
        $path = $attachments[$index] ?? null;

        if (! is_string($path) || $path === '' || str_contains($path, '..') || ! Str::startsWith($path, 'assets/')) {
            abort(404);
        }

        $disk = Storage::disk('local');

        if (! $disk->exists($path)) {
            abort(404);
        }

        $headers = [
            'Cache-Control'          => 'private, no-store, no-cache, must-revalidate',
            'X-Content-Type-Options' => 'nosniff',
        ];

        $filename = basename($path);

        if ($request->boolean('download')) {
            return $disk->download($path, $filename, $headers);
        }

        return $disk->response($path, $filename, $headers);
    }
}
