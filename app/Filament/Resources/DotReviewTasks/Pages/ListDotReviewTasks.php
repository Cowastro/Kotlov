<?php

namespace App\Filament\Resources\DotReviewTasks\Pages;

use App\Filament\Resources\DotReviewTasks\DotReviewTaskResource;
use Filament\Resources\Pages\ListRecords;

final class ListDotReviewTasks extends ListRecords
{
    protected static string $resource = DotReviewTaskResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
