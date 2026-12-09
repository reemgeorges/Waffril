<?php

namespace App\Filament\Support;

use Filament\Forms\Components\Hidden;
use Filament\Schemas\Components\Utilities\Get;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

final class AutomaticCategorySlug
{
    public static function make(string $table): Hidden
    {
        return Hidden::make('slug')->dehydrateStateUsing(
            fn (Get $get, ?Model $record): string => $record && $record->getTable() === $table && filled($record->getAttribute('slug'))
                ? (string) $record->getAttribute('slug')
                : Fields::uniqueSlug($table, Str::substr(Str::slug((string) $get('name.en')), 0, 110))
        );
    }
}
