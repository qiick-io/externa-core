<?php

declare(strict_types=1);

namespace App\Mcp\Resources;

use Laravel\Mcp\Server\Attributes\Description;
use Laravel\Mcp\Server\Attributes\MimeType;
use Laravel\Mcp\Server\Attributes\Name;
use Laravel\Mcp\Server\Attributes\Title;
use Laravel\Mcp\Server\Contracts\HasUriTemplate;
use Laravel\Mcp\Support\UriTemplate;

/** Continue the catalog from the URI returned by the previous page. */
#[Name('collections_page')]
#[Title('Collections index page')]
#[Description('Follow the next_uri from a page of the collections index.')]
#[MimeType('application/json')]
class CollectionsPage extends CollectionsIndex implements HasUriTemplate
{
    public function uriTemplate(): UriTemplate
    {
        return new UriTemplate('externa://collections/page/{cursor}');
    }
}
