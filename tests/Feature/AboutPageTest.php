<?php

it('shows the public about page without signing in', function () {
    $this->get('/tentang')
        ->assertOk()
        ->assertSee('Tentang')
        ->assertSee(route('register'));
});
