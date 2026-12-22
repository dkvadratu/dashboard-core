<?php

namespace Dkvadratu\DashboardCore\Filament\Resources\Users;

use Dkvadratu\DashboardCore\Filament\Resources\Users\Pages\ManageUsers;
use Filament\Actions\DeleteAction;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Table;
use Illuminate\Auth\Access\Response;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;
use UnitEnum;

class UserResource extends Resource
{
    protected static ?string $recordTitleAttribute = 'name';

    protected static ?string $slug = 'users';

    protected static string|UnitEnum|null $navigationGroup = 'System';

    public static function getModel(): string
    {
        return config('auth.providers.users.model');
    }

    public static function isEnabled(): bool
    {
        return (bool) config('dashboard.user_crud_enabled', is_file(base_path('.dashboard-user-crud-installed')));
    }

    public static function getAuthorizationResponse(string|UnitEnum $action, ?Model $record = null): Response
    {
        $user = Filament::auth()->user();

        if (! static::isEnabled() || ! $user?->is_admin || ($user?->is_mcp_service_account ?? false)
            || ($record?->is_mcp_service_account ?? false)) {
            return Response::deny();
        }

        if (in_array($action, ['delete', 'forceDelete'], true) && $record?->is($user)) {
            return Response::deny('You cannot delete your own account.');
        }

        return parent::getAuthorizationResponse($action, $record);
    }

    public static function getEloquentQuery(): Builder
    {
        $query = parent::getEloquentQuery();
        $model = $query->getModel();

        if ($model->getConnection()->getSchemaBuilder()->hasColumn($model->getTable(), 'is_mcp_service_account')) {
            $query->where(fn (Builder $query) => $query
                ->where('is_mcp_service_account', false)
                ->orWhereNull('is_mcp_service_account'));
        }

        return $query;
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(255),
            TextInput::make('email')->email()->required()->maxLength(255)->unique(ignoreRecord: true),
            TextInput::make('password')->password()->revealable()->autocomplete('new-password')
                ->afterStateHydrated(fn (TextInput $component) => $component->state(null))
                ->required(fn (string $operation): bool => $operation === 'create')
                ->rule(Password::defaults())->maxLength(255)
                ->dehydrated(fn (?string $state): bool => filled($state))
                ->helperText('Leave empty when editing to keep the current password.'),
            Toggle::make('is_admin')->label('Administrator')->default(false)
                ->disabled(fn (?Model $record): bool => $record?->is(Filament::auth()->user()) ?? false)
                ->helperText('Administrators must verify their email and set up two-factor authentication.'),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([
            TextColumn::make('name')->searchable()->sortable(),
            TextColumn::make('email')->searchable()->sortable(),
            IconColumn::make('is_admin')->label('Administrator')->boolean(),
            TextColumn::make('email_verified_at')->label('Email verified')->dateTime()->placeholder('Not verified'),
        ])->filters([TernaryFilter::make('is_admin')->label('Administrator')])
            ->defaultSort('name')
            ->recordActions([
                EditAction::make()
                    ->mutateRecordDataUsing(fn (array $data): array => Arr::only($data, ['name', 'email', 'is_admin']))
                    ->using(fn (Model $record, array $data): Model => static::saveUser($data, $record)),
                DeleteAction::make(),
            ]);
    }

    public static function saveUser(array $data, ?Model $record = null): Model
    {
        static::authorize($record ? 'update' : 'create', $record);

        $record ??= new (static::getModel());
        $attributes = Arr::only($data, ['name', 'email', 'is_admin']);

        if ($record->is(Filament::auth()->user()) && array_key_exists('is_admin', $attributes) && ! $attributes['is_admin']) {
            throw ValidationException::withMessages(['is_admin' => 'You cannot remove your own administrator access.']);
        }

        if (! $record->exists) {
            $attributes['is_admin'] ??= false;
            $attributes['email_verified_at'] = null;
        } elseif (isset($attributes['email']) && $attributes['email'] !== $record->email) {
            $attributes['email_verified_at'] = null;
        }

        if (filled($data['password'] ?? null)) {
            $attributes['password'] = Hash::make($data['password']);

            if ($record->exists && $record->getRememberTokenName()) {
                $attributes[$record->getRememberTokenName()] = Str::random(60);
            }
        }

        // is_admin deliberately remains guarded on the application's User model.
        $record->forceFill($attributes)->save();

        return $record;
    }

    public static function getPages(): array
    {
        return ['index' => ManageUsers::route('/')];
    }
}
