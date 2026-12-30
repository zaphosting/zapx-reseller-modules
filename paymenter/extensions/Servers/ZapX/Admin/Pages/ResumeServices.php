<?php

namespace Paymenter\Extensions\Servers\ZapX\Admin\Pages;

use App\Helpers\ExtensionHelper;
use App\Models\Service;
use Exception;
use Filament\Actions\Action;
use Filament\Forms\Components\Hidden;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Filament\Schemas\Components\EmbeddedTable;
use Filament\Schemas\Components\Text;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Concerns\InteractsWithTable;
use Filament\Tables\Contracts\HasTable;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Auth;
use Paymenter\Extensions\Servers\ZapX\ZapX;
use ZapX\Reseller\Reactivator;

/**
 * Admin page "ZapX resume": bring back a service whose ZapX term has ended or whose cancellation is still pending.
 * The dialog shows the price first; only its button starts the new term and charges the ZapX account.
 */
class ResumeServices extends Page implements HasTable
{
    use InteractsWithTable;

    protected static ?string $slug = 'zapx-resume';

    protected static ?string $title = 'ZapX resume';

    protected ?string $subheading = 'Bring back a terminated or ended service while ZapX still keeps its data. The price is shown before anything is charged.';

    // Methods instead of the static properties, whose types differ between Filament 3 (Paymenter up to 1.2) and later.
    public static function getNavigationGroup(): ?string
    {
        return 'Extensions';
    }

    public static function getNavigationIcon(): ?string
    {
        return 'ri-restart-line';
    }

    /** Needs Paymenter 1.3 or later; older versions load the class, but never show the page. */
    public static function canAccess(): bool
    {
        return class_exists(EmbeddedTable::class) && (bool) Auth::user()?->hasPermission('admin.services.update');
    }

    public function content(Schema $schema): Schema
    {
        return $schema->components([EmbeddedTable::make()]);
    }

    public function table(Table $table): Table
    {
        return $table
            ->query(fn (): Builder => Service::query()
                ->whereHas('product.server', fn (Builder $query) => $query->where('extension', 'ZapX'))
                // Set by the first order: a service without it never had a ZapX service.
                ->whereHas('properties', fn (Builder $query) => $query->where('key', ZapX::PROP_CUSTOMER_ID)->where('value', '!=', '')))
            ->defaultSort('id', 'desc')
            ->columns([
                TextColumn::make('id')->label('ID')->sortable()->searchable(),
                TextColumn::make('user.name')->label('User'),
                TextColumn::make('product.name')->label('Product'),
                TextColumn::make('status')->badge()->color(fn (string $state): string => match ($state) {
                    'active' => 'success',
                    'suspended' => 'warning',
                    'cancelled' => 'danger',
                    default => 'gray',
                }),
                TextColumn::make('expires_at')->label('Expires At')->date()->sortable(),
            ])
            ->filters([
                SelectFilter::make('status')->multiple()->options([
                    'active' => 'Active', 'pending' => 'Pending', 'suspended' => 'Suspended', 'cancelled' => 'Cancelled',
                ]),
            ])
            ->recordActions([$this->resumeAction()]);
    }

    private function resumeAction(): Action
    {
        return Action::make('resume')
            ->label('Resume')
            ->icon('ri-restart-line')
            ->modalHeading(fn (Service $record): string => 'Resume service #' . $record->id)
            ->schema([
                Text::make(fn (Get $get): string => (string) $get('message')),
                Hidden::make('message'),
                Hidden::make('price_cents'),
            ])
            ->modalSubmitActionLabel('Resume now')
            ->mountUsing(function (Schema $schema, Action $action, Service $record): void {
                try {
                    $target = self::extension($record)->resumeStatus($record);
                } catch (Exception $e) {
                    $this->fail($action, $e->getMessage());
                }
                if ($target === null || $target['status']['state'] === Reactivator::STATE_UNAVAILABLE) {
                    $this->fail($action, $target['status']['message'] ?? 'There is nothing to resume: the ZapX subscription is running, or ZapX no longer knows an earlier service.');
                }
                $schema->fill([
                    'message' => $target['status']['message'],
                    'price_cents' => $target['status']['priceCents'],
                ]);
            })
            ->action(function (array $data, Action $action, Service $record): void {
                try {
                    $price = $data['price_cents'] ?? null;
                    $result = self::extension($record)->resumeZapXService($record, $price !== null && $price !== '' ? (int) $price : null);
                } catch (Exception $e) {
                    $this->fail($action, $e->getMessage());
                }
                if ($result['result'] === Reactivator::RESULT_PAYMENT_REQUIRED) {
                    Notification::make()->title('Payment needed')->body($result['message'])->warning()->persistent()
                        // Your own invoice at ZapX: never pass this link on to the client.
                        ->actions($result['paymentUrl'] !== null
                            ? [Action::make('pay')->label('Open the payment page')->url($result['paymentUrl'], shouldOpenInNewTab: true)]
                            : [])
                        ->send();

                    return;
                }
                $hint = match ($record->status) {
                    Service::STATUS_ACTIVE => '',
                    Service::STATUS_SUSPENDED => ' The service is still suspended in Paymenter: run "Unsuspend server".',
                    default => ' Set the service to Active in Paymenter and check its expiry date.',
                };
                Notification::make()->title('Service resumed')->body($result['message'] . $hint)->success()->persistent()->send();
            });
    }

    private function fail(Action $action, string $message): never
    {
        Notification::make()->title('Not resumed')->body($message)->danger()->persistent()->send();
        $action->halt();
        throw new Exception($message); // halt() has already left this method
    }

    private static function extension(Service $service): ZapX
    {
        return new ZapX(ExtensionHelper::settingsToArray($service->product->server->settings));
    }
}
