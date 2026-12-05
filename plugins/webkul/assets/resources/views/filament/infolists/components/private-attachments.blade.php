@php
    $record = $getRecord();
    $attachments = array_values(array_filter((array) ($record?->attachments ?? []), fn ($item): bool => filled($item)));
    $type = $attachmentType ?? 'document';
@endphp

<div class="space-y-2">
    @forelse ($attachments as $index => $path)
        @php
            $filename = basename((string) $path);
            $ext = strtolower(pathinfo($filename, PATHINFO_EXTENSION));
            $isImage = in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif'], true);
            $viewUrl = route('assets.attachments.show', ['type' => $type, 'id' => $record->getKey(), 'index' => $index]);
            $downloadUrl = $viewUrl . '?download=1';
        @endphp

        <div class="flex items-center justify-between gap-4 rounded-lg border border-gray-200 bg-white p-3 dark:border-white/10 dark:bg-white/5">
            <div class="flex min-w-0 items-center gap-3">
                @if ($isImage)
                    <a href="{{ $viewUrl }}" target="_blank" rel="noopener noreferrer" class="shrink-0">
                        <img
                            src="{{ $viewUrl }}"
                            alt="{{ $filename }}"
                            class="h-12 w-12 rounded-md border border-gray-200 object-cover dark:border-white/10"
                        />
                    </a>
                @else
                    <div class="flex h-10 w-10 shrink-0 items-center justify-center rounded-md bg-primary-50 text-primary-600 dark:bg-primary-500/10 dark:text-primary-400">
                        <x-filament::icon icon="heroicon-o-document-text" class="h-5 w-5" />
                    </div>
                @endif

                <div class="min-w-0">
                    <p class="truncate text-sm font-medium text-gray-900 dark:text-white">{{ $filename }}</p>
                    <p class="text-xs uppercase text-gray-500 dark:text-gray-400">{{ $ext ?: 'FILE' }}</p>
                </div>
            </div>

            <div class="flex shrink-0 items-center gap-2">
                <x-filament::button
                    tag="a"
                    href="{{ $viewUrl }}"
                    target="_blank"
                    rel="noopener noreferrer"
                    size="xs"
                    color="gray"
                    icon="heroicon-o-eye"
                >
                    {{ __('filament-actions::view.single.label') }}
                </x-filament::button>

                <x-filament::button
                    tag="a"
                    href="{{ $downloadUrl }}"
                    size="xs"
                    color="primary"
                    icon="heroicon-o-arrow-down-tray"
                >
                    {{ __('filament-forms::components.file_upload.actions.download.label') }}
                </x-filament::button>
            </div>
        </div>
    @empty
        <p class="text-sm text-gray-500 dark:text-gray-400">—</p>
    @endforelse
</div>
