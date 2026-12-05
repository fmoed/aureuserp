<!DOCTYPE html>
<html lang="{{ app()->getLocale() }}" dir="{{ $isRtl ? 'rtl' : 'ltr' }}">
<head>
    <meta http-equiv="Content-Type" content="text/html; charset=utf-8" />
    <style type="text/css">
        @page {
            margin: 28px 32px;
        }

        html, body, table, th, td, div, span, p, b, strong {
            font-family: 'DejaVu Sans', 'Helvetica', 'Arial', sans-serif !important;
        }

        body {
            font-size: 12px;
            color: #1f2937;
            line-height: 1.5;
            margin: 0;
        }

        .header-table {
            width: 100%;
            border-bottom: 2px solid #1e3a8a;
            padding-bottom: 12px;
            margin-bottom: 18px;
        }

        .header-table td {
            vertical-align: top;
        }

        .company-name {
            font-size: 18px;
            font-weight: bold;
            color: #1e3a8a;
        }

        .doc-title {
            font-size: 17px;
            font-weight: bold;
            color: #111827;
        }

        .badge {
            display: inline-block;
            padding: 2px 8px;
            border-radius: 4px;
            font-size: 11px;
            background-color: #eff6ff;
            color: #1d4ed8;
            border: 1px solid #bfdbfe;
        }

        .meta-box {
            width: 100%;
            border: 1px solid #d1d5db;
            border-collapse: collapse;
            margin-bottom: 18px;
        }

        .meta-box td {
            padding: 7px 10px;
            border: 1px solid #e5e7eb;
            width: 50%;
        }

        .meta-label {
            color: #6b7280;
            font-size: 11px;
        }

        .meta-value {
            font-weight: bold;
            color: #111827;
        }

        .items-table {
            width: 100%;
            border-collapse: collapse;
            margin-bottom: 18px;
        }

        .items-table th {
            background-color: #1e3a8a;
            color: #ffffff;
            padding: 8px;
            font-size: 11px;
            border: 1px solid #1e3a8a;
            text-align: {{ $isRtl ? 'right' : 'left' }};
        }

        .items-table td {
            padding: 7px 8px;
            border: 1px solid #d1d5db;
            font-size: 11px;
            vertical-align: top;
        }

        .terms-box {
            background-color: #f9fafb;
            border: 1px solid #e5e7eb;
            padding: 10px 12px;
            margin-bottom: 24px;
            font-size: 11px;
            color: #374151;
        }

        .signatures-table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 28px;
        }

        .signatures-table td {
            width: 33.33%;
            text-align: center;
            vertical-align: top;
            padding: 8px 12px;
        }

        .sig-line {
            margin-top: 44px;
            border-top: 1px dashed #6b7280;
            padding-top: 6px;
            font-size: 11px;
            color: #4b5563;
        }
    </style>
</head>
<body>
    <table class="header-table">
        <tr>
            <td style="width: 55%; text-align: {{ $isRtl ? 'right' : 'left' }};">
                <div class="company-name">{{ $record->company?->name ?? config('app.name') }}</div>
                @if ($record->company?->phone || $record->company?->email)
                    <div style="font-size: 11px; color: #4b5563; margin-top: 4px;">
                        {{ collect([$record->company?->phone, $record->company?->email])->filter()->implode(' | ') }}
                    </div>
                @endif
            </td>
            <td style="width: 45%; text-align: {{ $isRtl ? 'left' : 'right' }};">
                <div class="doc-title">{{ $record->type->getLabel() }}</div>
                <div style="margin-top: 4px;">
                    <strong>#{{ $record->number }}</strong>
                    <span class="badge">{{ $record->status->getLabel() }}</span>
                </div>
            </td>
        </tr>
    </table>

    <table class="meta-box">
        <tr>
            <td>
                <div class="meta-label">{{ __('assets::filament/resources/custody-document.infolist.entries.from') }}</div>
                <div class="meta-value">{{ $record->from_display }}</div>
            </td>
            <td>
                <div class="meta-label">{{ __('assets::filament/resources/custody-document.infolist.entries.to') }}</div>
                <div class="meta-value">{{ $record->to_display }}</div>
            </td>
        </tr>
        <tr>
            <td>
                <div class="meta-label">{{ __('assets::filament/resources/custody-document.table.columns.occurred-at') }}</div>
                <div class="meta-value">{{ $record->occurred_at?->format('Y-m-d H:i') ?? '—' }}</div>
            </td>
            <td>
                <div class="meta-label">{{ __('assets::filament/resources/custody-document.infolist.entries.expected-return-at') }}</div>
                <div class="meta-value">{{ $record->expected_return_at?->format('Y-m-d') ?? '—' }}</div>
            </td>
        </tr>
    </table>

    <table class="items-table">
        <thead>
            <tr>
                <th style="width: 6%;">#</th>
                <th style="width: 18%;">{{ __('assets::filament/resources/asset.table.columns.asset-tag') }}</th>
                <th style="width: 32%;">{{ __('assets::filament/resources/asset.table.columns.product') }}</th>
                <th style="width: 18%;">{{ __('assets::filament/resources/asset.table.columns.serial-no') }}</th>
                <th style="width: 11%;">{{ __('assets::filament/resources/asset-custody.table.columns.quantity') }}</th>
                <th style="width: 15%;">{{ __('assets::filament/resources/asset.table.columns.condition') }}</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($record->lines as $index => $line)
                <tr>
                    <td>{{ $index + 1 }}</td>
                    <td><strong>{{ $line->asset?->asset_tag ?? '—' }}</strong></td>
                    <td>
                        {{ $line->product?->name ?? '—' }}
                        @if ($line->product?->model)
                            <div style="color: #6b7280; font-size: 10px;">{{ $line->product->model }}</div>
                        @endif
                    </td>
                    <td>
                        {{ $line->asset?->serial_no ?? '—' }}
                        @if (filled($line->asset?->secondary_serial_no))
                            <div style="color: #6b7280; font-size: 10px;">{{ $line->asset->secondary_serial_no }}</div>
                        @endif
                    </td>
                    <td>{{ \Webkul\Asset\Models\Asset::formatQuantity($line->quantity) }}</td>
                    <td>{{ ($line->condition_after ?? $line->condition_before)?->getLabel() ?? '—' }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    @if (filled($record->note))
        <div class="terms-box">
            <strong>{{ __('assets::filament/resources/custody-document.form.fields.note') }}:</strong>
            <div>{{ $record->note }}</div>
        </div>
    @endif

    <div class="terms-box">
        {{ filled($terms) ? $terms : __('assets::filament/resources/custody-document.print.default-terms') }}
    </div>

    <table class="signatures-table">
        <tr>
            <td>
                <strong>{{ __('assets::filament/resources/custody-document.print.deliverer') }}</strong>
                <div class="sig-line">{{ __('assets::filament/resources/custody-document.print.signature') }}</div>
            </td>
            <td>
                <strong>{{ __('assets::filament/resources/custody-document.print.receiver') }}</strong>
                <div class="sig-line">{{ __('assets::filament/resources/custody-document.print.signature') }}</div>
            </td>
            <td>
                <strong>{{ __('assets::filament/resources/custody-document.print.approver') }}</strong>
                <div class="sig-line">{{ $record->confirmedBy?->name ?? __('assets::filament/resources/custody-document.print.signature') }}</div>
            </td>
        </tr>
    </table>
</body>
</html>
