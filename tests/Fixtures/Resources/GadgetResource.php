<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources;

use Filament\Forms\Components\TextInput;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use OfflineAgency\FilamentMongoDB\Actions\SyncedDeleteAction;
use OfflineAgency\FilamentMongoDB\Contracts\SyncsWithMongoAutoSync;
use OfflineAgency\FilamentMongoDB\Tests\Fixtures\Models\Gadget;

class GadgetResource extends Resource implements SyncsWithMongoAutoSync
{
    protected static ?string $model = Gadget::class;

    protected static ?string $slug = 'gadgets';

    protected static ?string $recordTitleAttribute = 'name';

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('name')->required(),
        ]);
    }

    public static function table(Table $table): Table
    {
        return $table->columns([TextColumn::make('name')])->recordActions([SyncedDeleteAction::make()]);
    }

    public static function getPages(): array
    {
        return [
            'index' => GadgetResource\Pages\ListGadgets::route('/'),
            'create' => GadgetResource\Pages\CreateGadget::route('/create'),
            'edit' => GadgetResource\Pages\EditGadget::route('/{record}/edit'),
        ];
    }
}
