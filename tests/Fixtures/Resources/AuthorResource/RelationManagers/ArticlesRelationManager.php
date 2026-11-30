<?php

namespace OfflineAgency\FilamentMongoDB\Tests\Fixtures\Resources\AuthorResource\RelationManagers;

use Filament\Actions\AssociateAction;
use Filament\Actions\DissociateAction;
use Filament\Actions\DissociateBulkAction;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;

/**
 * The native association actions on synchronised records (Article, synchronised by ArticleResource in the admin
 * panel): they save the foreign key of an article without Auto Sync, and are refused.
 */
class ArticlesRelationManager extends RelationManager
{
    protected static string $relationship = 'articles';

    protected static ?string $recordTitleAttribute = 'title';

    public function table(Table $table): Table
    {
        return $table
            ->columns([TextColumn::make('title')])
            ->headerActions([AssociateAction::make()])
            ->recordActions([DissociateAction::make()])
            ->toolbarActions([DissociateBulkAction::make(), DissociateBulkAction::make('dissociateQuery')->fetchSelectedRecords(false)]);
    }
}
