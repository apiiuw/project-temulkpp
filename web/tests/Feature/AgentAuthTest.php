<?php

use App\Models\Agent;
use App\Models\Pimpinan;
use App\Models\Superadmin;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

test('agent login page can be rendered', function () {
    $response = $this->get(route('login'));

    $response->assertOk();
    $response->assertSee('Masuk ke Portal Internal TemuLKPP.');
});

test('agent can login and is redirected to dashboard', function () {
    $agent = Agent::create([
        'name' => 'Agent 1',
        'email' => 'agent.auth@temulkpp.com',
        'password' => 'Agent@12345',
    ]);

    $tab = 'tabagentauth';

    $response = $this->post(route('login.store'), [
        'email' => $agent->email,
        'password' => 'Agent@12345',
        '_tab' => $tab,
    ]);

    $response->assertRedirect(route('agent.dashboard', ['_tab' => $tab]));

    // Sesi login aktif selama tab ikut dibawa (perilaku multi-tab).
    $this->get(route('agent.dashboard', ['_tab' => $tab]))->assertOk();
    $this->assertAuthenticatedAs($agent, 'agent');
});

test('non agent account cannot login from agent form', function () {
    User::factory()->create([
        'name' => 'Regular User',
        'email' => 'user@example.com',
        'password' => 'Agent@12345',
    ]);

    $response = $this->from(route('login'))->post(route('login.store'), [
        'email' => 'user@example.com',
        'password' => 'Agent@12345',
    ]);

    $response->assertRedirect(route('login'));
    $response->assertSessionHasErrors('email');
    $this->assertGuest();
});

test('agent dashboard requires authenticated agent account', function () {
    $response = $this->get(route('agent.dashboard'));

    $response->assertRedirect(route('login'));
});

test('login page stays open when an actor is already logged in', function () {
    $agent = Agent::create([
        'name' => 'Agent 1',
        'email' => 'agent.login@temulkpp.com',
        'password' => 'Agent@12345',
    ]);

    $this->actingAs($agent, 'agent')
        ->get(route('login'))
        ->assertOk()
        ->assertSee('Masuk ke sistem');
});

test('pimpinan can open the login page without logging out first', function () {
    $pimpinan = Pimpinan::create([
        'name' => 'Pimpinan 1',
        'email' => 'pimpinan.login@temulkpp.com',
        'password' => 'Pimpinan@12345',
    ]);

    $this->actingAs($pimpinan, 'pimpinan')
        ->get(route('login'))
        ->assertOk()
        ->assertSee('Masuk ke sistem');
});

test('superadmin can open the login page without logging out first', function () {
    $superadmin = Superadmin::create([
        'name' => 'Superadmin',
        'email' => 'superadmin.login@temulkpp.com',
        'password' => 'password',
    ]);

    $this->actingAs($superadmin, 'superadmin')
        ->get(route('login'))
        ->assertOk()
        ->assertSee('Masuk ke sistem');
});

test('one browser can be logged in as every actor at once', function () {
    $superadmin = Superadmin::create([
        'name' => 'Superadmin',
        'email' => 'superadmin.multi@temulkpp.com',
        'password' => 'password',
    ]);
    $agent = Agent::create([
        'name' => 'Agent Multi',
        'email' => 'agent.multi@temulkpp.com',
        'password' => 'Agent@12345',
    ]);
    $pimpinan = Pimpinan::create([
        'name' => 'Pimpinan Multi',
        'email' => 'pimpinan.multi@temulkpp.com',
        'password' => 'Pimpinan@12345',
    ]);

    $tabs = [
        'superadmin' => ['user' => $superadmin, 'password' => 'password', 'tab' => 'tabsuperadmin'],
        'agent' => ['user' => $agent, 'password' => 'Agent@12345', 'tab' => 'tabagentmulti'],
        'pimpinan' => ['user' => $pimpinan, 'password' => 'Pimpinan@12345', 'tab' => 'tabpimpinan'],
    ];

    foreach ($tabs as $guard => $session) {
        $this->post(route('login.store'), [
            'email' => $session['user']->email,
            'password' => $session['password'],
            '_tab' => $session['tab'],
        ])->assertRedirect(route("{$guard}.dashboard", ['_tab' => $session['tab']]));
    }

    // Setiap aktor tetap login di tabnya sendiri.
    foreach ($tabs as $guard => $session) {
        $this->get(route("{$guard}.dashboard", ['_tab' => $session['tab']]))->assertOk();
        $this->assertAuthenticatedAs($session['user'], $guard);
    }
});

test('logout only ends the requested actor session', function () {
    $superadmin = Superadmin::create([
        'name' => 'Superadmin',
        'email' => 'superadmin.logout@temulkpp.com',
        'password' => 'password',
    ]);
    $agent = Agent::create([
        'name' => 'Agent Logout',
        'email' => 'agent.logout@temulkpp.com',
        'password' => 'Agent@12345',
    ]);

    $superadminTab = 'tabsuperlogout';
    $agentTab = 'tabagentlogout';

    $this->post(route('login.store'), [
        'email' => $superadmin->email,
        'password' => 'password',
        '_tab' => $superadminTab,
    ]);
    $this->post(route('login.store'), [
        'email' => $agent->email,
        'password' => 'Agent@12345',
        '_tab' => $agentTab,
    ]);

    $logoutResponse = $this->post(route('logout'), ['_tab' => $agentTab, 'guard' => 'agent']);
    $logoutResponse->assertRedirect(route('login'));

    // Hapus sesi tab agent, sesi tab superadmin tetap utuh.
    $logoutResponse->assertSessionMissing("tab_auth.{$agentTab}");
    $logoutResponse->assertSessionHas("tab_auth.{$superadminTab}");

    // Tab superadmin tidak terpengaruh logout tab agent.
    $this->get(route('superadmin.dashboard', ['_tab' => $superadminTab]))->assertOk();
    $this->assertAuthenticatedAs($superadmin, 'superadmin');
});

test('logout without a guard ends every actor session', function () {
    $superadmin = Superadmin::create([
        'name' => 'Superadmin',
        'email' => 'superadmin.logoutall@temulkpp.com',
        'password' => 'password',
    ]);
    $agent = Agent::create([
        'name' => 'Agent Logout All',
        'email' => 'agent.logoutall@temulkpp.com',
        'password' => 'Agent@12345',
    ]);

    $this->post(route('login.store'), [
        'email' => $superadmin->email,
        'password' => 'password',
        '_tab' => 'tabsuperall',
    ]);
    $this->post(route('login.store'), [
        'email' => $agent->email,
        'password' => 'Agent@12345',
        '_tab' => 'tabagentall',
    ]);

    $logoutResponse = $this->post(route('logout'));
    $logoutResponse->assertRedirect(route('login'));
    $logoutResponse->assertSessionMissing('tab_auth');

    $this->assertGuest('superadmin');
    $this->assertGuest('agent');

    // Kedua tab tidak punya sesi login lagi.
    $this->get(route('superadmin.dashboard', ['_tab' => 'tabsuperall']))->assertRedirect(route('login'));
    $this->get(route('agent.dashboard', ['_tab' => 'tabagentall']))->assertRedirect(route('login'));
});

test('agent pages keep their own sidebar when other actors are logged in', function () {
    $superadmin = Superadmin::create([
        'name' => 'Superadmin Sidebar',
        'email' => 'superadmin.sidebar@temulkpp.com',
        'password' => 'password',
    ]);
    $agent = Agent::create([
        'name' => 'Agent Sidebar',
        'email' => 'agent.sidebar@temulkpp.com',
        'password' => 'Agent@12345',
    ]);

    $this->post(route('login.store'), [
        'email' => $superadmin->email,
        'password' => 'password',
        '_tab' => 'tabsupersidebar',
    ]);
    $this->post(route('login.store'), [
        'email' => $agent->email,
        'password' => 'Agent@12345',
        '_tab' => 'tabagentsidebar',
    ]);

    $response = $this->get(route('agent.dashboard', ['_tab' => 'tabagentsidebar']));

    $response->assertOk();
    $response->assertSee('whitespace-nowrap">Agent</h1>', false);
    $response->assertDontSee('whitespace-nowrap">Superadmin</h1>', false);
});
