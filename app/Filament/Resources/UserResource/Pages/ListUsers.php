<?php

declare(strict_types=1);

namespace App\Filament\Resources\UserResource\Pages;

use App\Actions\Export\BuildHubExport;
use App\Filament\Resources\UserResource;
use Filament\Actions\Action;
use Filament\Resources\Pages\ListRecords;
use Illuminate\Support\Facades\Log;
use Symfony\Component\HttpFoundation\BinaryFileResponse;

class ListUsers extends ListRecords
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('export_for_new_hub')
                ->label(__('Export for new hub'))
                ->icon('heroicon-o-arrow-down-tray')
                ->visible(fn (): bool => (bool) auth()->user()?->hasRole('admin'))
                ->action(function (BuildHubExport $export): BinaryFileResponse {
                    Log::info('Hub export downloaded.', ['user_id' => auth()->id()]);

                    return response()
                        ->download($export->build(), 'zenonhub-export-' . now()->format('Y-m-d') . '.zip')
                        ->deleteFileAfterSend();
                }),
        ];
    }
}
