<?php

namespace App\Filament\Resources\CustomerOrderBlocks\Pages;

use App\Filament\Resources\CustomerOrderBlocks\CustomerOrderBlockResource;
use App\Filament\Support\BusinessAction;
use App\Services\Customer\CustomerOrderBlockService;
use App\Support\Phone\PhoneNumber;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Resources\Pages\ManageRecords;

class ManageCustomerOrderBlocks extends ManageRecords
{
    protected static string $resource = CustomerOrderBlockResource::class;

    protected function getHeaderActions(): array
    {
        return [
            // Block a phone, whether or not it has an account yet.
            Action::make('blockPhone')->label(__('admin.order_blocks.block_phone'))->icon('heroicon-o-hand-raised')->color('danger')
                ->visible(fn () => CustomerOrderBlockResource::canBlock())
                ->schema([
                    TextInput::make('phone')->label(__('admin.fields.phone'))->tel()->required()->maxLength(20)
                        ->helperText(__('admin.help.syrian_mobile'))
                        ->rule(fn () => function (string $attribute, $value, \Closure $fail) {
                            if (PhoneNumber::syrianMobile((string) $value) === null) {
                                $fail(__('messages.customer.syrian_mobile_only'));
                            }
                        }),
                    Textarea::make('reason')->label(__('admin.order_blocks.reason'))->required()->maxLength(500)->rows(3),
                ])
                ->modalDescription(__('admin.order_blocks.block_help'))
                ->action(fn (array $data) => BusinessAction::run(
                    fn ($admin) => app(CustomerOrderBlockService::class)->blockPhone($data['phone'], $data['reason'], $admin),
                    __('admin.order_blocks.blocked_done'))),
        ];
    }
}
