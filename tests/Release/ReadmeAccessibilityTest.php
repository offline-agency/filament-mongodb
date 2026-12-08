<?php

use League\CommonMark\GithubFlavoredMarkdownConverter;

it('keeps the published README navigable with headings and gives its linked badges accessible names', function () {
    $markdown = file_get_contents(__DIR__.'/../../README.md');
    $html = (new GithubFlavoredMarkdownConverter)->convert($markdown);
    $document = new DOMDocument;
    $document->loadHTML('<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body>'.$html.'</body></html>', LIBXML_NONET);
    $xpath = new DOMXPath($document);

    expect($xpath->query('//h1')->length)->toBe(1);
    $previous = 0;
    foreach ($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6') as $heading) {
        $level = (int) substr($heading->nodeName, 1);
        expect(trim($heading->textContent))->not->toBe('')
            ->and($level)->toBeLessThanOrEqual($previous + 1);
        $previous = $level;
    }

    expect($xpath->query('//a/img')->length)->toBeGreaterThan(0);
    foreach ($document->getElementsByTagName('a') as $link) {
        $name = $link->textContent;
        foreach ($link->getElementsByTagName('img') as $image) {
            $name .= ' '.$image->getAttribute('alt');
        }
        expect(trim($name))->not->toBe('')
            ->and(trim($name))->not->toMatch('/^(badge|image|click here|here|link)$/i');
    }

    foreach ($document->getElementsByTagName('table') as $table) {
        $headers = $table->getElementsByTagName('th');
        expect($headers->length)->toBeGreaterThan(0);
        foreach ($headers as $header) {
            expect(trim($header->textContent))->not->toBe('');
        }
    }
});

it('keeps every documentation page navigable, with one title, ordered headings and labelled tables', function (string $page) {
    $html = (new GithubFlavoredMarkdownConverter)->convert((string) file_get_contents($page));
    $document = new DOMDocument;
    $document->loadHTML('<!doctype html><html lang="en"><head><meta charset="utf-8"></head><body>'.$html.'</body></html>', LIBXML_NONET);
    $xpath = new DOMXPath($document);

    expect($xpath->query('//h1')->length)->toBe(1);
    $previous = 0;
    foreach ($xpath->query('//h1|//h2|//h3|//h4|//h5|//h6') as $heading) {
        $level = (int) substr($heading->nodeName, 1);
        expect($level)->toBeLessThanOrEqual($previous + 1);
        $previous = $level;
    }
    foreach ($document->getElementsByTagName('table') as $table) {
        expect($table->getElementsByTagName('th')->length)->toBeGreaterThan(0);
    }
    foreach ($document->getElementsByTagName('a') as $link) {
        $target = $link->getAttribute('href');
        if (! preg_match('#^(https?:|\#)#', $target)) {
            expect(file_exists(dirname($page).'/'.explode('#', $target)[0]))->toBeTrue("{$page} links to a missing {$target}");
        }
    }
})->with(fn () => glob(__DIR__.'/../../docs/*.md'));
