<?php

use App\Enums\RoleEnum;
use App\Models\User;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;

/**
 * The chat hub sits in the shared PageLayout gutter like every other page: the
 * shared FilterBar (search and saved views) lives in the page header filter row,
 * above the two-pane panel.
 */
beforeEach(function (): void {
    $this->seed(PermissionSeeder::class);
    $this->seed(RoleSeeder::class);

    $admin = User::factory()->create();
    $admin->assignRole(RoleEnum::SuperAdmin->value);
    $this->actingAs($admin);
});

it('insets the chat hub by the same 16px gutter as the other pages', function (): void {
    $page = visit('/chat');

    $page->assertPresent('[data-test="chat-hub"]')
        ->assertScript(<<<'JS'
(() => {
  const main = document.querySelector('#main-content').getBoundingClientRect();
  const hub = document.querySelector('[data-test="chat-hub"]').getBoundingClientRect();

  // Measure from the inside of the panel frame (1px border).
  const frame = parseFloat(getComputedStyle(document.querySelector('#main-content')).borderLeftWidth) || 0;

  return Math.round(hub.left - main.left - frame) === 16 && Math.round(main.right - hub.right - frame) === 16;
})()
JS)
        ->assertNoJavaScriptErrors();
});

it('switches saved views and filters archived private chats from the filter bar', function (): void {
    $page = visit('/chat');

    $page->assertPresent('button[aria-label="Collection, Saved views"]')
        ->assertScript("document.querySelector('button[aria-label=\"Collection, Saved views\"]').getBoundingClientRect().height === 32")
        ->assertPresent('[data-test="chat-list-empty"]')
        ->assertPresent('[data-test="chat-pane-empty"]')
        ->assertMissing('[data-slot="filter-bar"] button:has-text("Filters")')
        ->click('button[aria-label="Collection, Saved views"]')
        ->click('[role="menuitem"]:has-text("Users")')
        ->wait(1)
        ->assertQueryStringHas('tab', 'private')
        ->assertPresent('button[aria-label="Users, Saved views"]')
        ->assertVisible('[data-slot="filter-bar"] button:has-text("Filters")')
        ->click('[data-slot="filter-bar"] button:has-text("Filters")')
        ->click('[cmdk-item]:has-text("Show archived")')
        ->wait(1)
        ->assertQueryStringHas('archived', '1')
        ->assertNoJavaScriptErrors();
});

it('puts the chat filter bar above the thread list, spanning the page gutter', function (): void {
    $page = visit('/chat');

    $page->assertPresent('[data-slot="page-header"] [data-test="chat-filter-q"]')
        ->assertPresent('[data-slot="page-header"] button[aria-label="Collection, Saved views"]')
        ->assertScript(<<<'JS'
(() => {
  const bar = document.querySelector('[data-test="chat-filter-q"] [data-slot="filter-bar"]').getBoundingClientRect();
  const list = document.querySelector('[data-test="chat-hub"] aside').getBoundingClientRect();

  // The shared bar spans the page gutter; the thread list sits below it.
  return Math.round(bar.left) === Math.round(list.left) && bar.width >= list.width && bar.bottom <= list.top;
})()
JS)
        ->assertNoJavaScriptErrors();
});

it('uses a filled New chat button and centres the empty thread list', function (): void {
    $page = visit('/chat');

    $page->assertScript("document.querySelector('[data-test=\"chat-new\"]').classList.contains('bg-primary')")
        ->assertScript(<<<'JS'
(() => {
  const list = document.querySelector('[data-test="chat-list"]').getBoundingClientRect();
  const empty = document.querySelector('[data-test="chat-list-empty"]').getBoundingClientRect();

  return Math.abs((empty.top + empty.height / 2) - (list.top + list.height / 2)) <= 2;
})()
JS)
        ->assertNoJavaScriptErrors();
});

it('shows the disabled composer under the empty pane when no thread is selected', function (): void {
    $page = visit('/chat');

    $page->assertPresent('[data-test="chat-pane-empty"]')
        ->assertPresent('[data-test="chat-composer-placeholder"] textarea[disabled]')
        ->assertNoJavaScriptErrors();
});
