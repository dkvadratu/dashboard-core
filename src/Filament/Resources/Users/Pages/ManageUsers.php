<?php

namespace Dkvadratu\DashboardCore\Filament\Resources\Users\Pages;

use Dkvadratu\DashboardCore\Filament\Resources\Users\UserResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Database\Eloquent\Model;

class ManageUsers extends ManageRecords
{
    protected static string $resource = UserResource::class;

    protected function getHeaderActions(): array
    {
        return [CreateAction::make()->using(fn (array $data): Model => UserResource::saveUser($data))];
    }
}
