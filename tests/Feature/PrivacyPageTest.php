<?php

use Inertia\Testing\AssertableInertia;

test('anyone can open the privacy page', function () {
    $this->get('/privacy')
        ->assertOk()
        ->assertInertia(fn (AssertableInertia $page) => $page->component('Privacy'));
});

test('the sitemap lists the privacy page', function () {
    $this->get('/sitemap.xml')->assertOk()->assertSee(route('privacy'));
});
