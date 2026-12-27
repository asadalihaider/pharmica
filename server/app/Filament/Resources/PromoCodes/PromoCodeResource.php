<?php

namespace App\Filament\Resources\PromoCodes;

use App\Filament\Concerns\RoleAbilities;
use App\Filament\Resources\PromoCodes\Pages\CreatePromoCode;
use App\Filament\Resources\PromoCodes\Pages\EditPromoCode;
use App\Filament\Resources\PromoCodes\Pages\ListPromoCodes;
use App\Modules\Promotions\Exceptions\PromoCodeRefused;
use App\Modules\Promotions\Models\PromoCode;
use App\Modules\Promotions\PromoCodes;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use Filament\Actions\EditAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The store's promo codes (PRM-2; Q-129, Q-150), kept by an owner or manager: code, percent off,
 * cap in whole rupees (stored as paisa), valid from and to (inclusive business dates) and active.
 * The code cannot be changed after creation and there is no delete: a code is retired by turning
 * it off. Every change goes through App\Modules\Promotions\PromoCodes; this screen only maps input.
 */
class PromoCodeResource extends Resource
{
    use RoleAbilities;

    protected const ABILITIES = [
        'viewAny' => Permissions::PROMO_CODES,
        'create' => Permissions::PROMO_CODES,
        'update' => Permissions::PROMO_CODES,
    ];

    protected static ?string $model = PromoCode::class;

    protected static ?string $navigationLabel = 'Promo codes';

    protected static string|UnitEnum|null $navigationGroup = 'Setup';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('code')
                ->required()
                ->maxLength(20)
                ->regex('/\A\s*[A-Za-z0-9]{1,20}\s*\z/')
                ->helperText('Letters and digits, up to 20, saved in capitals. It cannot be changed later.')
                ->disabledOn('edit')
                ->dehydrated(fn (string $operation) => $operation === 'create'),
            TextInput::make('percent_off')
                ->label('Percent off')
                ->required()
                ->integer()
                ->minValue(1)
                ->maxValue(100)
                ->suffix('%'),
            TextInput::make('cap_rupees')
                ->label('Most taken off one bill')
                ->required()
                ->integer()
                ->minValue(1)
                ->maxValue(PromoCodes::MAX_CAP_RUPEES)
                ->prefix('Rs'),
            DatePicker::make('valid_from')->label('Valid from')->required()->native()->format('Y-m-d'),
            DatePicker::make('valid_to')->label('Valid to')->required()->native()->format('Y-m-d')->afterOrEqual('valid_from'),
            Toggle::make('active')->default(true),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('code')->searchable()->sortable(),
                TextColumn::make('percent_off')->label('Percent off')->suffix('%')->sortable(),
                TextColumn::make('cap_paisa')->label('Cap')->formatStateUsing(fn (int $state) => self::rupees($state)),
                TextColumn::make('valid_from')->label('Valid from')->sortable(),
                TextColumn::make('valid_to')->label('Valid to')->sortable(),
                IconColumn::make('active')->boolean(),
            ])
            ->defaultSort('code')
            ->recordActions([EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListPromoCodes::route('/'),
            'create' => CreatePromoCode::route('/create'),
            'edit' => EditPromoCode::route('/{record}/edit'),
        ];
    }

    public static function actor(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }

    /** "Rs 1,000" for whole rupees, else with paisa. */
    public static function rupees(int $paisa): string
    {
        return $paisa % 100 === 0 ? 'Rs '.number_format(intdiv($paisa, 100)) : 'Rs '.number_format($paisa / 100, 2);
    }

    /** The refusal as an error on its form field. */
    public static function fieldError(PromoCodeRefused $e): ValidationException
    {
        $field = match ($e->field) {
            'cap_paisa' => 'cap_rupees',
            'id' => 'code',
            default => $e->field,
        };

        return ValidationException::withMessages(["data.{$field}" => $e->getMessage()]);
    }
}
