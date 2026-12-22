<?php

it('shows not found, not a database error, for a word where a record number belongs', function (string $path) {
    [$owner] = ownerWithShop();

    $this->actingAs($owner)->get($path)->assertNotFound();
})->with(['/orders/create', '/products/abc/edit', '/customers/abc', '/inbox/abc']);
