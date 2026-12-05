<?php

namespace Webkul\Asset\Filament\Resources\AssetResource\Actions;

use Filament\Actions\Action;
use Filament\Actions\BulkAction;
use Filament\Forms\Components\TextInput;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Support\Collection;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Webkul\Asset\Models\Asset;
use Webkul\Support\Traits\PDFHandler;

class PrintAssetLabelsAction
{
    use PDFHandler;

    public static function make(): Action
    {
        return Action::make('printLabels')
            ->label(__('assets::filament/resources/asset.actions.print-labels.label'))
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->authorize(fn (Asset $record): bool => (bool) auth()->user()?->can('view', $record))
            ->modalHeading(__('assets::filament/resources/asset.actions.print-labels.modal-heading'))
            ->modalSubmitActionLabel(__('assets::filament/resources/asset.actions.print-labels.submit'))
            ->schema([
                TextInput::make('copies')
                    ->label(__('assets::filament/resources/asset.actions.print-labels.fields.copies'))
                    ->helperText(__('assets::filament/resources/asset.actions.print-labels.fields.copies-help'))
                    ->numeric()
                    ->integer()
                    ->minValue(1)
                    ->maxValue(200)
                    ->default(fn (Asset $record): int => $record->isQuantityTracked()
                        ? min(50, max(1, (int) $record->available_quantity))
                        : 1)
                    ->required(),
            ])
            ->action(function (Asset $record, array $data): StreamedResponse {
                $record->loadMissing(['product', 'company']);

                $copies = max(1, min(200, (int) ($data['copies'] ?? 1)));
                $labels = static::buildLabelsPayload(collect([$record]), $copies);
                $safeTag = str_replace(['/', '\\'], '-', (string) ($record->asset_tag ?: $record->id));

                return static::streamLabelsPdf($labels, "Asset-Labels-{$safeTag}.pdf");
            });
    }

    public static function makeBulk(): BulkAction
    {
        return BulkAction::make('printLabels')
            ->label(__('assets::filament/resources/asset.actions.print-labels.bulk-label'))
            ->icon('heroicon-o-printer')
            ->authorize(fn (): bool => (bool) auth()->user()?->can('viewAny', Asset::class))
            ->action(function (Collection $records): StreamedResponse {
                if ($records instanceof EloquentCollection) {
                    $records->loadMissing(['product', 'company']);
                }

                $labels = static::buildLabelsPayload($records, 1);

                return static::streamLabelsPdf($labels, 'Asset-Labels.pdf');
            });
    }

    /**
     * @param  Collection<int, Asset>  $records
     * @return Collection<int, array<string, ?string>>
     */
    protected static function buildLabelsPayload(Collection $records, int $copies = 1): Collection
    {
        return $records->flatMap(function (Asset $record) use ($copies): array {
            $payload = [
                'company_name'        => $record->company?->name,
                'product_name'        => $record->product?->name ?? '',
                'model'               => $record->product?->model,
                'asset_tag'           => $record->asset_tag,
                'serial_no'           => $record->serial_no,
                'secondary_serial_no' => $record->secondary_serial_no,
            ];

            return array_fill(0, $copies, $payload);
        })->values();
    }

    /**
     * @param  Collection<int, array<string, ?string>>  $labels
     */
    protected static function streamLabelsPdf(Collection $labels, string $filename): StreamedResponse
    {
        $html = view('assets::filament.resources.assets.actions.print-labels', [
            'labels' => $labels,
        ])->render();

        $pdf = (new static)->generatePDF($html);

        return response()->streamDownload(function () use ($pdf): void {
            echo $pdf->output();
        }, $filename);
    }
}
