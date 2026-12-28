<?php

namespace App\Filament\Resources\Customers;

use App\Filament\Concerns\RoleAbilities;
use App\Filament\Resources\Customers\Pages\EditCustomer;
use App\Filament\Resources\Customers\Pages\ListCustomers;
use App\Filament\Resources\Customers\Pages\ViewCustomer;
use App\Modules\Customers\CustomerAdmin;
use App\Modules\Customers\Exceptions\CustomerRefused;
use App\Modules\Customers\Models\Customer;
use App\Modules\Tenancy\Models\User;
use App\Modules\Users\Permissions;
use Filament\Actions\EditAction;
use Filament\Actions\ViewAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Infolists\Components\RepeatableEntry;
use Filament\Infolists\Components\TextEntry;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Validation\ValidationException;
use UnitEnum;

/**
 * The store's customers on the web (ACC-1; Q-157, Q-158), for an owner or manager: the list with
 * phone, khata balance, credit limit and last bill; a statement of khata movements with the
 * running balance; and editing of the name, phone and credit limit (whole rupees, stored as
 * paisa). The suspense customer is never listed. No payments and no delete here. Every change
 * goes through App\Modules\Customers\CustomerAdmin; this screen only maps input.
 */
class CustomerResource extends Resource
{
    use RoleAbilities;

    protected const ABILITIES = [
        'viewAny' => Permissions::CUSTOMERS,
        'view' => Permissions::CUSTOMERS,
        'update' => Permissions::CUSTOMERS,
    ];

    protected static ?string $model = Customer::class;

    protected static ?string $navigationLabel = 'Customers';

    protected static string|UnitEnum|null $navigationGroup = 'Sales';

    public static function getEloquentQuery(): Builder
    {
        /** @var Builder<Customer> $query */
        $query = parent::getEloquentQuery();

        return $query->listed();
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required()->maxLength(CustomerAdmin::MAX_NAME),
            TextInput::make('phone')
                ->tel()
                ->regex('/\A[0-9\s\-+()]*\z/')
                ->rule(fn () => function (string $attribute, mixed $value, \Closure $fail): void {
                    if (trim((string) $value) !== '' && CustomerAdmin::digits((string) $value) === null) {
                        $fail('Enter the phone as digits, e.g. 0300 1234567.');
                    }
                })
                ->helperText('Digits only are kept, and +92 becomes 0. One phone is one khata account.'),
            TextInput::make('credit_limit_rupees')
                ->label('Credit limit')
                ->required()
                ->integer()
                ->minValue(0)
                ->prefix('Rs'),
        ]);
    }

    public static function infolist(Schema $schema): Schema
    {
        return $schema->components([
            TextEntry::make('name'),
            TextEntry::make('phone')->placeholder('—'),
            TextEntry::make('balance_paisa')->label('On khata')->formatStateUsing(fn ($state) => CustomerAdmin::rupees((int) $state)),
            TextEntry::make('credit_limit_paisa')->label('Credit limit')->formatStateUsing(fn ($state) => CustomerAdmin::rupees((int) $state)),
            RepeatableEntry::make('statement')
                ->label('Khata statement')
                ->state(fn (Customer $record): array => app(CustomerAdmin::class)->statement((int) $record->id))
                ->placeholder('No khata movements yet.')
                ->columnSpanFull()
                ->columns(5)
                ->schema([
                    TextEntry::make('date')->label('Date'),
                    TextEntry::make('receipt_number')->label('Receipt')->placeholder('—'),
                    TextEntry::make('kind')->label('Movement'),
                    TextEntry::make('amount_paisa')->label('Amount')->formatStateUsing(fn ($state) => CustomerAdmin::rupees((int) $state)),
                    TextEntry::make('balance_paisa')->label('Balance')->formatStateUsing(fn ($state) => CustomerAdmin::rupees((int) $state)),
                ]),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('name')->searchable()->sortable(),
                TextColumn::make('phone')->searchable()->placeholder('—'),
                TextColumn::make('balance_paisa')->label('Khata')->formatStateUsing(fn ($state) => CustomerAdmin::rupees((int) $state))->sortable(),
                TextColumn::make('credit_limit_paisa')->label('Limit')->formatStateUsing(fn ($state) => CustomerAdmin::rupees((int) $state))->sortable(),
                TextColumn::make('last_bill_at')->label('Last bill')->date('M j, Y', 'Asia/Karachi')->placeholder('—')->sortable(),
            ])
            ->defaultSort('name')
            ->recordActions([ViewAction::make(), EditAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListCustomers::route('/'),
            'view' => ViewCustomer::route('/{record}'),
            'edit' => EditCustomer::route('/{record}/edit'),
        ];
    }

    public static function actor(): User
    {
        /** @var User $user */
        $user = Filament::auth()->user();

        return $user;
    }

    /** The refusal as an error on its form field. */
    public static function fieldError(CustomerRefused $e): ValidationException
    {
        $field = match ($e->field) {
            'credit_limit_paisa' => 'credit_limit_rupees',
            'id' => 'name',
            default => $e->field,
        };

        return ValidationException::withMessages(["data.{$field}" => $e->getMessage()]);
    }
}
