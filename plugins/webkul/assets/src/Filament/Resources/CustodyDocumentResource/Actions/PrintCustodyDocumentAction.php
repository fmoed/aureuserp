<?php

namespace Webkul\Asset\Filament\Resources\CustodyDocumentResource\Actions;

use Filament\Actions\Action;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Webkul\Asset\Models\CustodyDocument;
use Webkul\Asset\Settings\AssetSettings;
use Webkul\Support\SupportServiceProvider;
use Webkul\Support\Traits\PDFHandler;

class PrintCustodyDocumentAction
{
    use PDFHandler;

    public static function make(?string $name = 'printDocument'): Action
    {
        return Action::make($name)
            ->label(__('assets::filament/resources/custody-document.actions.print.label'))
            ->icon('heroicon-o-printer')
            ->color('gray')
            ->authorize(fn (CustodyDocument $record): bool => (bool) auth()->user()?->can('view', $record))
            ->action(function (CustodyDocument $record): StreamedResponse {
                $record->loadMissing([
                    'company',
                    'lines.asset',
                    'lines.product.category',
                    'lines.fromSite',
                    'fromWarehouse',
                    'fromEmployee.department',
                    'fromSite',
                    'toWarehouse',
                    'toEmployee.department',
                    'toSite',
                    'confirmedBy',
                    'creator',
                ]);

                $isRtl = SupportServiceProvider::isRtl();
                $settings = app(AssetSettings::class);

                $html = view('assets::filament.resources.custody-documents.actions.print-custody-document', [
                    'record' => $record,
                    'isRtl'  => $isRtl,
                    'terms'  => $settings->custody_receipt_terms,
                ])->render();

                $pdf = (new static)->generatePDF($html);

                $safeNumber = str_replace(['/', '\\'], '-', (string) ($record->number ?: $record->id));

                return response()->streamDownload(function () use ($pdf): void {
                    echo $pdf->output();
                }, "Custody-Document-{$safeNumber}.pdf");
            });
    }
}
