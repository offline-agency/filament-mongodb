<?php

namespace App\Filament\Resources\Articles\Pages;

use Filament\Forms\Components\TextInput;
use Filament\Schemas\Schema;

/**
 * The Filament counterpart of ArticleWriter::rename(): a form with the title only. The categories are not in the
 * form state (omitted), so they are kept, and their MiniArticle copies receive the new title.
 */
class RenameArticle extends EditArticle
{
    public function form(Schema $schema): Schema
    {
        return $schema->components([
            TextInput::make('title')->formatStateUsing(fn (mixed $state) => is_array($state) ? getTranslatedContent($state) : $state)->required(),
        ]);
    }
}
