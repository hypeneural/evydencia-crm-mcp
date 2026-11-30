<?php
declare(strict_types=1);

/**
 * Full Illuminate Capsule (:memory: SQLite) Integration Test Suite for Universal Campaign Engine.
 * Covers Scenarios 1–35 and 39 from the Universal Campaign Intelligence V1 plan using 100% synthetic data.
 *
 * Requires EVYD_CRM_APP_PATH (or local/VPS Laravel vendor/autoload.php) for Illuminate Database/Facades.
 * If Illuminate vendor is unavailable (e.g. minimal PHP-only CI), exits cleanly with SKIPPED notice.
 */

$candidates = array_filter([
    getenv('EVYD_CRM_APP_PATH') ?: null,
    'C:\\Projetos\\hypeneural\\evydencia-crm',
    '/var/www/evydencia/current',
]);

$autoload = null;
foreach ($candidates as $dir) {
    $path = rtrim((string) $dir, '/\\') . DIRECTORY_SEPARATOR . 'vendor' . DIRECTORY_SEPARATOR . 'autoload.php';
    if (is_file($path)) {
        $autoload = $path;
        break;
    }
}

if ($autoload === null) {
    fwrite(STDOUT, "campaign-engine-scenarios: SKIPPED (EVYD_CRM_APP_PATH vendor/autoload.php not available)\n");
    exit(0);
}

require_once $autoload;

use Illuminate\Container\Container;
use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Events\Dispatcher;
use Illuminate\Support\Facades\Facade;

// Boot isolated Illuminate Container + Capsule (:memory: SQLite)
$container = new Container();
$capsule = new Capsule($container);
$capsule->addConnection([
    'driver' => 'sqlite',
    'database' => ':memory:',
    'prefix' => '',
]);
$capsule->setEventDispatcher(new Dispatcher($container));
$capsule->setAsGlobal();
$capsule->bootEloquent();

$container->instance('db', $capsule->getDatabaseManager());
$container->instance('db.schema', $capsule->schema());
$cfgRepo = $container->bound('config') ? $container->make('config') : new \Illuminate\Config\Repository();
$cfgRepo->set('app.timezone', 'America/Sao_Paulo');
$cfgRepo->set('proposals.hash_key', str_repeat('p', 32));
$container->instance('config', $cfgRepo);
Facade::setFacadeApplication($container);

require_once __DIR__ . '/../scripts/lib/campaigns/campaign-statistics-query.php';

$passed = 0;
$failed = 0;
function sAssert(bool $cond, string $label): void
{
    global $passed, $failed;
    if ($cond) {
        $passed++;
        return;
    }
    $failed++;
    fwrite(STDERR, "FAIL: {$label}\n");
}

function sAssertThrows(callable $fn, string $expectedCode, string $label): void
{
    global $passed, $failed;
    try {
        $fn();
        $failed++;
        fwrite(STDERR, "FAIL (expected throw {$expectedCode}): {$label}\n");
    } catch (Throwable $e) {
        if ($e->getMessage() === $expectedCode) {
            $passed++;
        } else {
            $failed++;
            fwrite(STDERR, "FAIL (expected {$expectedCode}, got {$e->getMessage()}): {$label}\n");
        }
    }
}

$schema = \Illuminate\Support\Facades\Schema::class;
$db = \Illuminate\Support\Facades\DB::class;

// Build production-faithful SQLite schema (subset matching exact audited columns)
$schema::create('cities', function ($t): void {
    $t->increments('id');
    $t->string('name');
});
$schema::create('customers', function ($t): void {
    $t->increments('id');
    $t->string('uuid')->nullable();
    $t->string('name')->nullable();
    $t->string('whatsapp')->nullable();
    $t->string('phone')->nullable();
    $t->string('whatsapp_e164')->nullable();
    $t->string('phone_e164')->nullable();
    $t->integer('city_id')->nullable();
    $t->string('created_at')->nullable();
});
$schema::create('leads', function ($t): void {
    $t->increments('id');
    $t->string('name')->nullable();
    $t->string('whatsapp')->nullable();
    $t->string('status')->default('recent');
    $t->string('created_at')->nullable();
});
$schema::create('campaigns', function ($t): void {
    $t->increments('id');
    $t->string('name');
    $t->string('product_reference')->nullable();
    $t->string('product_slug')->nullable();
    $t->string('communication_class')->default('marketing');
    $t->string('suppression_scope_type')->nullable();
    $t->string('suppression_scope_key')->nullable();
    $t->integer('lead_integration')->default(0);
    $t->string('created_at')->nullable();
});
$schema::create('proposal_flows', function ($t): void {
    $t->increments('id');
    $t->string('slug')->nullable();
    $t->integer('with_name_campaign_id')->nullable();
    $t->integer('without_name_campaign_id')->nullable();
    $t->integer('active')->default(1);
});
$schema::create('products_notifications', function ($t): void {
    $t->increments('id');
    $t->integer('campaign_id');
});
$schema::create('chatbots', function ($t): void {
    $t->increments('id');
    $t->integer('campaign_id');
});
$schema::create('campaign_scheduleds', function ($t): void {
    $t->increments('id');
    $t->integer('campaign_id');
    $t->integer('customer_id')->nullable();
    $t->string('kind')->nullable();
    $t->text('suppression_snapshot')->nullable();
    $t->string('start_at')->nullable();
    $t->string('created_at')->nullable();
});
$schema::create('campaign_scheduled_contacts', function ($t): void {
    $t->increments('id');
    $t->integer('campaign_scheduled_id');
    $t->integer('lead_id')->nullable();
    $t->string('name')->nullable();
    $t->string('whatsapp')->nullable();
    $t->string('status')->default('scheduled');
    $t->string('type')->default('commom');
    $t->text('content')->nullable();
    $t->string('created_at')->nullable();
});
$schema::create('scheduled_contact_stage', function ($t): void {
    $t->increments('id');
    $t->integer('scheduled_contact_id');
    $t->integer('stage_id');
    $t->string('created_at')->nullable();
});
$schema::create('campaign_contact_stage_runs', function ($t): void {
    $t->increments('id');
    $t->integer('campaign_scheduled_contact_id');
    $t->integer('campaign_stage_id');
    $t->integer('stage_order')->default(1);
    $t->string('status')->default('done');
    $t->string('created_at')->nullable();
});
$schema::create('campaign_stage_action_deliveries', function ($t): void {
    $t->increments('id');
    $t->integer('campaign_scheduled_id')->nullable();
    $t->integer('campaign_scheduled_contact_id');
    $t->integer('campaign_stage_id');
    $t->string('channel')->default('whatsapp');
    $t->string('status')->default('sent');
    $t->string('created_at')->nullable();
});
$schema::create('campaign_stage_action_delivery_items', function ($t): void {
    $t->increments('id');
    $t->integer('delivery_id');
    $t->string('channel')->default('whatsapp');
    $t->string('provider')->default('zapi');
    $t->integer('integration_account_id')->nullable();
    $t->string('provider_recipient')->nullable();
    $t->string('provider_message_id')->nullable();
    $t->string('status')->default('sent');
    $t->string('outbox_status')->nullable();
    $t->string('sent_at')->nullable();
    $t->string('accepted_at')->nullable();
    $t->string('delivered_at')->nullable();
    $t->string('read_at')->nullable();
    $t->string('failed_at')->nullable();
});
$schema::create('proposal_dispatches', function ($t): void {
    $t->increments('id');
    $t->string('uuid')->nullable();
    $t->string('request_id')->nullable();
    $t->integer('selected_campaign_id')->nullable();
    $t->integer('campaign_scheduled_id')->nullable();
    $t->integer('campaign_scheduled_contact_id')->nullable();
    $t->integer('resolved_customer_id')->nullable();
    $t->string('personalization_name')->nullable();
    $t->string('phone_e164')->nullable();
    $t->string('phone_national')->nullable();
    $t->string('phone_hash')->nullable();
    $t->string('status')->default('scheduled');
    $t->string('eligibility_status')->nullable();
    $t->string('scheduled_at')->nullable();
    $t->string('created_at')->nullable();
});
$schema::create('proposal_intents', function ($t): void {
    $t->increments('id');
    $t->string('request_id')->nullable();
    $t->integer('proposal_dispatch_id')->nullable();
    $t->integer('campaign_id')->nullable();
    $t->string('origin')->nullable();
    $t->string('state')->default('accepted');
    $t->string('phone_hash')->nullable();
    $t->text('command')->nullable();
    $t->string('accepted_at')->nullable();
    $t->string('created_at')->nullable();
});
$schema::create('natal_proposal_clicks', function ($t): void {
    $t->increments('id');
    $t->string('request_id')->nullable();
    $t->integer('proposal_dispatch_id')->nullable();
    $t->string('created_at')->nullable();
});
$schema::create('proposal_group_intents', function ($t): void {
    $t->increments('id');
    $t->string('request_id')->nullable();
    $t->string('created_at')->nullable();
});
$schema::create('products', function ($t): void {
    $t->increments('id');
    $t->string('name');
    $t->string('slug');
    $t->string('reference')->nullable();
});
$schema::create('orders', function ($t): void {
    $t->increments('id');
    $t->string('uuid')->nullable();
    $t->integer('customer_id');
    $t->string('created_at')->nullable();
});
$schema::create('orders_items', function ($t): void {
    $t->increments('id');
    $t->integer('order_id');
    $t->integer('product_id');
});
$schema::create('orders_status', function ($t): void {
    $t->increments('id');
    $t->integer('order_id');
    $t->string('status');
    $t->string('created_at')->nullable();
});
$schema::create('orders_installments', function ($t): void {
    $t->increments('id');
    $t->integer('order_id');
    $t->decimal('total', 10, 2)->default(0);
    $t->decimal('payment_total', 10, 2)->default(0);
    $t->string('payment_at')->nullable();
});
$schema::create('communication_suppressions', function ($t): void {
    $t->increments('id');
    $t->string('channel')->default('whatsapp');
    $t->string('communication_class')->default('marketing');
    $t->string('phone_lookup_hash')->nullable();
    $t->string('phone_e164')->nullable();
    $t->integer('customer_id')->nullable();
    $t->string('scope_type')->default('global');
    $t->string('scope_key')->nullable();
    $t->string('reason_code')->nullable();
    $t->string('starts_at')->nullable();
    $t->string('ends_at')->nullable();
    $t->string('revoked_at')->nullable();
    $t->string('created_at')->nullable();
});

// ==================== SEED SYNTHETIC FIXTURES ====================
$db::table('cities')->insert([
    ['id' => 1, 'name' => 'Florianópolis'],
    ['id' => 2, 'name' => 'São José'],
]);

$db::table('products')->insert([
    ['id' => 1, 'name' => 'Experiência Então é Natal', 'slug' => 'natal', 'reference' => 'enatal'],
    ['id' => 2, 'name' => 'Dia das Mães Clássico', 'slug' => 'dia-das-maes', 'reference' => 'dmaes'],
]);

// Customers (100% synthetic)
$db::table('customers')->insert([
    ['id' => 1, 'uuid' => '11111111-1111-4111-8111-000000000001', 'name' => 'Ana Compradora Natal 2026', 'whatsapp' => '48999990001', 'whatsapp_e164' => '+5548999990001', 'city_id' => 1, 'created_at' => '2024-10-01 10:00:00'],
    ['id' => 2, 'uuid' => '11111111-1111-4111-8111-000000000002', 'name' => 'Beatriz Não Comprou 2026', 'whatsapp' => '48999990002', 'whatsapp_e164' => '+5548999990002', 'city_id' => 2, 'created_at' => '2024-10-02 10:00:00'],
    ['id' => 3, 'uuid' => '11111111-1111-4111-8111-000000000003', 'name' => 'Carla Cancelou 2026', 'whatsapp' => '48999990003', 'whatsapp_e164' => '+5548999990003', 'city_id' => null, 'created_at' => '2024-10-03 10:00:00'],
    ['id' => 4, 'uuid' => '11111111-1111-4111-8111-000000000004', 'name' => 'Daniela Comprou Mães 2026', 'whatsapp' => '48999990004', 'whatsapp_e164' => '+5548999990004', 'city_id' => null, 'created_at' => '2024-10-04 10:00:00'],
    // Shared phone pair (#5 and #6 share +5548999990005!)
    ['id' => 5, 'uuid' => '11111111-1111-4111-8111-000000000005', 'name' => 'Eduardo Compartilhado A', 'whatsapp' => '48999990005', 'whatsapp_e164' => '+5548999990005', 'city_id' => 1, 'created_at' => '2025-01-01 10:00:00'],
    ['id' => 6, 'uuid' => '11111111-1111-4111-8111-000000000006', 'name' => 'Fernanda Compartilhada B', 'whatsapp' => '48999990005', 'whatsapp_e164' => '+5548999990005', 'city_id' => 1, 'created_at' => '2025-01-02 10:00:00'],
    // Legacy 8-digit customer (#7 has 8-digit 4899990007 vs 9-digit contact)
    ['id' => 7, 'uuid' => '11111111-1111-4111-8111-000000000007', 'name' => 'Gabriela Variante 8 Digitos', 'whatsapp' => '4899990007', 'whatsapp_e164' => '+554899990007', 'city_id' => null, 'created_at' => '2024-05-01 10:00:00'],
    // Opt-out customer (#8)
    ['id' => 8, 'uuid' => '11111111-1111-4111-8111-000000000008', 'name' => 'Helena OptOut Marketing', 'whatsapp' => '48999990008', 'whatsapp_e164' => '+5548999990008', 'city_id' => null, 'created_at' => '2024-05-02 10:00:00'],
]);

// Orders in 2026:
// Customer 1: valid Natal 2026 order
$db::table('orders')->insert(['id' => 9001, 'uuid' => '22222222-2222-4222-8222-000000009001', 'customer_id' => 1, 'created_at' => '2026-10-15 11:00:00']);
$db::table('orders_items')->insert(['order_id' => 9001, 'product_id' => 1]);
$db::table('orders_status')->insert(['order_id' => 9001, 'status' => 'payment_confirmed', 'created_at' => '2026-10-15 11:05:00']);
$db::table('orders_installments')->insert(['order_id' => 9001, 'total' => 480.00, 'payment_total' => 480.00, 'payment_at' => '2026-10-15 11:05:00']);

// Customer 3: aborted Natal 2026 order (MUST NOT count as valid buyer!)
$db::table('orders')->insert(['id' => 9003, 'uuid' => '22222222-2222-4222-8222-000000009003', 'customer_id' => 3, 'created_at' => '2026-10-16 11:00:00']);
$db::table('orders_items')->insert(['order_id' => 9003, 'product_id' => 1]);
$db::table('orders_status')->insert(['order_id' => 9003, 'status' => 'order_aborted', 'created_at' => '2026-10-16 12:00:00']);

// Customer 4: valid Dia das Mães 2026 order (buyer for qualquer_produto, NOT buyer for natal!)
$db::table('orders')->insert(['id' => 9004, 'uuid' => '22222222-2222-4222-8222-000000009004', 'customer_id' => 4, 'created_at' => '2026-04-20 15:00:00']);
$db::table('orders_items')->insert(['order_id' => 9004, 'product_id' => 2]);
$db::table('orders_status')->insert(['order_id' => 9004, 'status' => 'order_completed', 'created_at' => '2026-05-10 15:00:00']);
$db::table('orders_installments')->insert(['order_id' => 9004, 'total' => 350.00, 'payment_total' => 350.00, 'payment_at' => '2026-04-20 15:10:00']);

// Opt-out suppression for Customer 8
$db::table('communication_suppressions')->insert([
    'id' => 1,
    'channel' => 'whatsapp',
    'communication_class' => 'marketing',
    'phone_e164' => '+5548999990008',
    'phone_lookup_hash' => null,
    'customer_id' => 8,
    'scope_type' => 'global',
    'scope_key' => null,
    'reason_code' => 'customer_requested_optout',
    'starts_at' => '2026-09-01 10:00:00',
    'ends_at' => null,
    'revoked_at' => null,
    'created_at' => '2026-09-01 10:00:00',
]);

// Campaigns (covering empty, multi-year, identical names, operational, billing, pilot, candidate, flow)
$db::table('campaigns')->insert([
    ['id' => 293, 'name' => 'Natal 2024 - Proposta', 'product_slug' => 'natal', 'communication_class' => 'marketing', 'lead_integration' => 1, 'created_at' => '2024-09-01 09:00:00'],
    ['id' => 415, 'name' => 'Proposta Natal 2026 - Sem Nome', 'product_slug' => 'natal-2026', 'communication_class' => 'marketing', 'lead_integration' => 0, 'created_at' => '2025-10-20 09:00:00'],
    ['id' => 416, 'name' => 'Proposta Natal 2026 - Com Nome', 'product_slug' => 'natal-2026', 'communication_class' => 'marketing', 'lead_integration' => 0, 'created_at' => '2025-10-20 09:00:00'],
    ['id' => 500, 'name' => 'Campanha Vazia 2026', 'product_slug' => 'natal', 'communication_class' => 'marketing', 'lead_integration' => 0, 'created_at' => '2026-01-01 09:00:00'],
    ['id' => 501, 'name' => 'Campanha Duplicada', 'product_slug' => null, 'communication_class' => 'marketing', 'lead_integration' => 0, 'created_at' => '2025-01-01 09:00:00'],
    ['id' => 502, 'name' => 'Campanha Duplicada', 'product_slug' => null, 'communication_class' => 'marketing', 'lead_integration' => 0, 'created_at' => '2026-01-01 09:00:00'],
    ['id' => 503, 'name' => 'Notificação Sessão Agendada', 'product_slug' => 'natal', 'communication_class' => 'operational', 'lead_integration' => 0, 'created_at' => '2026-01-01 09:00:00'],
    ['id' => 504, 'name' => 'Teste Piloto Natal 2026', 'product_slug' => 'natal-2026', 'communication_class' => 'marketing', 'lead_integration' => 0, 'created_at' => '2026-01-01 09:00:00'],
    ['id' => 505, 'name' => 'Orçamento Pré-Venda Natal', 'product_slug' => 'natal', 'communication_class' => 'marketing', 'lead_integration' => 0, 'created_at' => '2024-08-01 09:00:00'],
    ['id' => 600, 'name' => 'Grande Campanha Paginacao', 'product_slug' => 'pascoa', 'communication_class' => 'marketing', 'lead_integration' => 0, 'created_at' => '2026-02-01 09:00:00'],
]);
$db::table('proposal_flows')->insert([
    ['id' => 1, 'slug' => 'natal-2026', 'with_name_campaign_id' => 416, 'without_name_campaign_id' => 415, 'active' => 1],
]);

// Schedules & Contacts:
// Campaign #293 (Natal 2024 - Proposta, reused in 2024 + 2025, BRT year boundary!)
$db::table('campaign_scheduleds')->insert([
    ['id' => 1001, 'campaign_id' => 293, 'customer_id' => null, 'suppression_snapshot' => null, 'start_at' => '2024-11-10 10:00:00', 'created_at' => '2024-11-10 10:00:00'],
    ['id' => 1002, 'campaign_id' => 293, 'customer_id' => null, 'suppression_snapshot' => null, 'start_at' => '2024-12-31 23:59:59', 'created_at' => '2024-12-31 23:59:59'],
    ['id' => 1003, 'campaign_id' => 293, 'customer_id' => null, 'suppression_snapshot' => null, 'start_at' => '2025-01-01 00:00:00', 'created_at' => '2025-01-01 00:00:00'],
    // Collective schedule with cs.customer_id=1 set on multi-contact schedule (MUST NOT attribute #1 to contact #106!)
    ['id' => 1004, 'campaign_id' => 501, 'customer_id' => 1, 'suppression_snapshot' => null, 'start_at' => '2025-06-01 10:00:00', 'created_at' => '2025-06-01 10:00:00'],
    // Campaign #416 (reused 2025 + 2026) + #415 (2026 modern + canary + today)
    ['id' => 2001, 'campaign_id' => 416, 'customer_id' => null, 'suppression_snapshot' => null, 'start_at' => '2025-10-25 14:00:00', 'created_at' => '2025-10-25 14:00:00'],
    ['id' => 2002, 'campaign_id' => 416, 'customer_id' => null, 'suppression_snapshot' => null, 'start_at' => '2026-10-01 10:00:00', 'created_at' => '2026-10-01 10:00:00'],
    ['id' => 2003, 'campaign_id' => 415, 'customer_id' => null, 'suppression_snapshot' => '{"source":"production_canary"}', 'start_at' => '2026-10-02 10:00:00', 'created_at' => '2026-10-02 10:00:00'],
    ['id' => 2004, 'campaign_id' => 415, 'customer_id' => null, 'suppression_snapshot' => null, 'start_at' => '2026-11-30 09:30:00', 'created_at' => '2026-11-30 09:30:00'],
    ['id' => 2005, 'campaign_id' => 505, 'customer_id' => null, 'suppression_snapshot' => null, 'start_at' => '2024-08-15 10:00:00', 'created_at' => '2024-08-15 10:00:00'],
]);

$db::table('campaign_scheduled_contacts')->insert([
    // 2024 proposals (Cust 1 bought Natal 2026, Cust 2 did NOT buy, Cust 3 aborted, Cust 4 bought Maes only, Unknown phone 99990099)
    ['id' => 101, 'campaign_scheduled_id' => 1001, 'lead_id' => null, 'name' => null, 'whatsapp' => '48999990001', 'status' => 'finished', 'created_at' => '2024-11-10 10:00:00'],
    ['id' => 102, 'campaign_scheduled_id' => 1001, 'lead_id' => null, 'name' => 'Bia Legada', 'whatsapp' => '48999990002', 'status' => 'finished', 'created_at' => '2024-11-10 10:01:00'],
    ['id' => 103, 'campaign_scheduled_id' => 1001, 'lead_id' => null, 'name' => '', 'whatsapp' => '48999990003', 'status' => 'finished', 'created_at' => '2024-11-10 10:02:00'],
    ['id' => 104, 'campaign_scheduled_id' => 1001, 'lead_id' => null, 'name' => '', 'whatsapp' => '48999990004', 'status' => 'finished', 'created_at' => '2024-11-10 10:03:00'],
    // Unknown customer (no match in customers -> purchased MUST be null, NOT false!)
    ['id' => 105, 'campaign_scheduled_id' => 1001, 'lead_id' => null, 'name' => 'Lead Sem Cliente', 'whatsapp' => '48999990099', 'status' => 'finished', 'created_at' => '2024-11-10 10:04:00'],
    // BRT Year boundary: 2024-12-31 23:59:59 vs 2025-01-01 00:00:00
    ['id' => 106, 'campaign_scheduled_id' => 1002, 'lead_id' => null, 'name' => 'Virada 2024', 'whatsapp' => '48999990008', 'status' => 'finished', 'created_at' => '2024-12-31 23:59:59'],
    ['id' => 107, 'campaign_scheduled_id' => 1003, 'lead_id' => null, 'name' => 'Virada 2025', 'whatsapp' => '48999990011', 'status' => 'finished', 'created_at' => '2025-01-01 00:00:00'],
    // Collective schedule (#1004 has 2 contacts + cs.customer_id=1 -> must ignore cs.customer_id!)
    ['id' => 108, 'campaign_scheduled_id' => 1004, 'lead_id' => null, 'name' => 'Coletivo A', 'whatsapp' => '48999990021', 'status' => 'scheduled', 'created_at' => '2025-06-01 10:00:00'],
    ['id' => 109, 'campaign_scheduled_id' => 1004, 'lead_id' => null, 'name' => 'Coletivo B', 'whatsapp' => '48999990022', 'status' => 'scheduled', 'created_at' => '2025-06-01 10:00:00'],
    // #416 reused in 2025 (must NOT show up in ano=2026!)
    ['id' => 201, 'campaign_scheduled_id' => 2001, 'lead_id' => null, 'name' => 'Contato 416 em 2025', 'whatsapp' => '48999990031', 'status' => 'finished', 'created_at' => '2025-10-25 14:00:00'],
    // #416 in 2026: linked 1:1 to dispatch + intent + click!
    ['id' => 202, 'campaign_scheduled_id' => 2002, 'lead_id' => null, 'name' => 'Ana Modern', 'whatsapp' => '48999990001', 'status' => 'finished', 'created_at' => '2026-10-01 10:00:00'],
    // #416 in 2026: duplicate resend to same phone (tests dedupe before limit!)
    ['id' => 203, 'campaign_scheduled_id' => 2002, 'lead_id' => null, 'name' => 'Ana Modern Reenvio', 'whatsapp' => '48999990001', 'status' => 'finished', 'created_at' => '2026-10-01 11:00:00'],
    // #416 in 2026: shared phone (#5 and #6) + provider_recipient mismatch!
    ['id' => 204, 'campaign_scheduled_id' => 2002, 'lead_id' => null, 'name' => 'Shared Contact', 'whatsapp' => '48999990005', 'status' => 'finished', 'created_at' => '2026-10-01 12:00:00'],
    // #416 in 2026: 9-digit contact matching 8-digit customer (#7) -> legacy_variant_candidate_unconfirmed!
    ['id' => 205, 'campaign_scheduled_id' => 2002, 'lead_id' => null, 'name' => 'Gabi 9 dig', 'whatsapp' => '48999990007', 'status' => 'finished', 'created_at' => '2026-10-01 13:00:00'],
    // #415 canary (excluded by default!)
    ['id' => 206, 'campaign_scheduled_id' => 2003, 'lead_id' => null, 'name' => 'Canary Monitor', 'whatsapp' => '48999990098', 'status' => 'finished', 'created_at' => '2026-10-02 10:00:00'],
    // #415 lead entered TODAY (2026-11-30 BRT) + landline!
    ['id' => 207, 'campaign_scheduled_id' => 2004, 'lead_id' => null, 'name' => 'Lead Hoje', 'whatsapp' => '48999990044', 'status' => 'scheduled', 'created_at' => '2026-11-30 09:30:00'],
    ['id' => 208, 'campaign_scheduled_id' => 2004, 'lead_id' => null, 'name' => 'Fixo Hoje', 'whatsapp' => '4832345678', 'status' => 'scheduled', 'created_at' => '2026-11-30 09:35:00'],
    // #505 textual candidate (excluded from confirmed proposals unless incluir_candidatas=true)
    ['id' => 209, 'campaign_scheduled_id' => 2005, 'lead_id' => null, 'name' => 'Candidato Textual', 'whatsapp' => '48999990055', 'status' => 'finished', 'created_at' => '2024-08-15 10:00:00'],
]);

// Legacy stage completion for contact #101 (pre-2026-08-13 -> unknown delivery, NOT delivered!)
$db::table('scheduled_contact_stage')->insert(['scheduled_contact_id' => 101, 'stage_id' => 10, 'created_at' => '2024-11-10 10:05:00']);

// Modern delivery evidence for contact #202 (delivered + read on Stage 716 revision!)
$db::table('campaign_contact_stage_runs')->insert([
    ['campaign_scheduled_contact_id' => 202, 'campaign_stage_id' => 716, 'stage_order' => 1, 'status' => 'done', 'created_at' => '2026-10-01 10:00:05'],
]);
$db::table('campaign_stage_action_deliveries')->insert([
    ['id' => 301, 'campaign_scheduled_id' => 2002, 'campaign_scheduled_contact_id' => 202, 'campaign_stage_id' => 716, 'channel' => 'whatsapp', 'status' => 'delivered', 'created_at' => '2026-10-01 10:00:06'],
    ['id' => 302, 'campaign_scheduled_id' => 2002, 'campaign_scheduled_contact_id' => 204, 'campaign_stage_id' => 716, 'channel' => 'whatsapp', 'status' => 'delivered', 'created_at' => '2026-10-01 12:00:06'],
]);
$db::table('campaign_stage_action_delivery_items')->insert([
    ['id' => 401, 'delivery_id' => 301, 'channel' => 'whatsapp', 'provider' => 'zapi', 'provider_recipient' => '5548999990001', 'provider_message_id' => 'z-msg-202', 'status' => 'read', 'sent_at' => '2026-10-01 10:00:06', 'accepted_at' => '2026-10-01 10:00:07', 'delivered_at' => '2026-10-01 10:00:08', 'read_at' => '2026-10-01 10:02:00'],
    // Mismatched provider_recipient on contact #204!
    ['id' => 402, 'delivery_id' => 302, 'channel' => 'whatsapp', 'provider' => 'zapi', 'provider_recipient' => '5548988887777', 'provider_message_id' => 'z-msg-204', 'status' => 'delivered', 'sent_at' => '2026-10-01 12:00:06', 'accepted_at' => '2026-10-01 12:00:07', 'delivered_at' => '2026-10-01 12:00:08', 'read_at' => null],
]);

// Proposal Dispatch + Intent + Click for contact #202 (MUST reconcile 1:1 as ONE event!)
$db::table('proposal_dispatches')->insert([
    ['id' => 501, 'uuid' => '33333333-3333-4333-8333-000000000501', 'request_id' => 'req-501', 'selected_campaign_id' => 416, 'campaign_scheduled_id' => 2002, 'campaign_scheduled_contact_id' => 202, 'resolved_customer_id' => 1, 'personalization_name' => 'Ana Proposal', 'phone_e164' => '+5548999990001', 'status' => 'scheduled', 'created_at' => '2026-10-01 10:00:00'],
    // Canary dispatch linked to contact #206
    ['id' => 502, 'uuid' => '33333333-3333-4333-8333-000000000502', 'request_id' => 'req-502', 'selected_campaign_id' => 415, 'campaign_scheduled_id' => 2003, 'campaign_scheduled_contact_id' => 206, 'resolved_customer_id' => null, 'personalization_name' => null, 'phone_e164' => '+5548999990098', 'status' => 'scheduled', 'created_at' => '2026-10-02 10:00:00'],
]);
$db::table('proposal_intents')->insert([
    ['id' => 601, 'request_id' => 'req-501', 'proposal_dispatch_id' => 501, 'campaign_id' => 416, 'origin' => 'extension', 'state' => 'scheduled', 'command' => '{"name":"Ana","phone":"+5548999990001"}', 'accepted_at' => '2026-10-01 09:59:59', 'created_at' => '2026-10-01 09:59:59'],
    // Unmaterialized intent (pending, no dispatch!) + undecryptable cipher payload
    ['id' => 602, 'request_id' => 'req-602', 'proposal_dispatch_id' => null, 'campaign_id' => 415, 'origin' => 'manager', 'state' => 'pending', 'command' => 'eyJpdiI6IkVOU1VSRU5PVExFQUtFRCJ9', 'accepted_at' => '2026-10-05 14:00:00', 'created_at' => '2026-10-05 14:00:00'],
]);
$db::table('natal_proposal_clicks')->insert([
    ['id' => 701, 'request_id' => 'req-501', 'proposal_dispatch_id' => 501, 'created_at' => '2026-10-01 09:59:58'],
]);

// Large dataset (>1,050 rows) in Campaign #600 with timestamp ties!
$db::table('campaign_scheduleds')->insert(['id' => 6001, 'campaign_id' => 600, 'start_at' => '2026-03-01 10:00:00', 'created_at' => '2026-03-01 10:00:00']);
$bulk = [];
for ($i = 1; $i <= 1060; $i++) {
    // Deliberate timestamp ties every 10 rows!
    $sec = (int) floor(($i - 1) / 10);
    $ts = (new DateTimeImmutable('2026-03-01 10:00:00', evyCampaignTimezone()))->modify('+' . $sec . ' seconds')->format('Y-m-d H:i:s');
    // Deliberate duplicate phone every 100 rows (10 duplicates -> 1,050 unique phones)
    $phoneIdx = ($i > 1050) ? ($i - 1050) : $i;
    $bulk[] = [
        'id' => 10000 + $i,
        'campaign_scheduled_id' => 6001,
        'lead_id' => null,
        'name' => 'Bulk ' . $i,
        'whatsapp' => sprintf('4898000%04d', $phoneIdx),
        'status' => 'finished',
        'created_at' => $ts,
    ];
}
foreach (array_chunk($bulk, 200) as $ch) {
    $db::table('campaign_scheduled_contacts')->insert($ch);
}

$secret = str_repeat('k', 43);
$op = '2';
$fixedNow = '2026-11-30 15:00:00';

// ==================== EXECUTE ALL SCENARIOS ====================

// Scenario 1 & 2: List all campaigns including empty (#500) & discover Natal 2024 proposals
$listAll = evyExecuteCampaignsList(['limite' => 50, 'as_of' => $fixedNow], $op, $secret);
sAssert($listAll['total_matching'] === 10, 'S1: Lists all 10 campaigns including empty campaign #500');
$emptyCamp = array_values(array_filter($listAll['rows'], static fn ($r): bool => $r['campaign_id'] === 500));
sAssert(count($emptyCamp) === 1 && $emptyCamp[0]['contact_count'] === 0, 'S1: Empty campaign #500 present with 0 contacts');

$listOnlyWithContacts = evyExecuteCampaignsList(['somente_com_contatos' => true, 'as_of' => $fixedNow], $op, $secret);
sAssert(!in_array(500, array_column($listOnlyWithContacts['rows'], 'campaign_id'), true), 'S1b: somente_com_contatos excludes empty #500');

$listNat2024 = evyExecuteCampaignsList(['produto' => 'natal', 'ano' => 2024, 'apenas_propostas' => true, 'as_of' => $fixedNow], $op, $secret);
sAssert(array_column($listNat2024['rows'], 'campaign_id') === [293], 'S2: Natal 2024 confirmed proposals returns #293 and excludes textual candidate #505 and operational #503');

// Scenario 4: Identical campaign names ambiguity warning
$listDup = evyExecuteCampaignsList(['busca' => 'Campanha Duplicada', 'as_of' => $fixedNow], $op, $secret);
sAssert(count($listDup['rows']) === 2 && in_array('multiple_campaigns_with_identical_name', $listDup['warnings'], true), 'S4: Identical campaign names flagged with ambiguity warning');

// Scenario 5 & 6: Contacts without lead_id, without customer, collective schedule guard
$colRes = evyExecuteCampaignsContacts(['campanha_id' => 501, 'as_of' => $fixedNow], $op, $secret);
sAssert($colRes['returned_count'] === 2, 'S5: Returns contacts from collective schedule');
sAssert($colRes['rows'][0]['cliente_uuid'] === null && $colRes['rows'][1]['cliente_uuid'] === null, 'S6: Collective schedule cs.customer_id=1 NOT falsely attributed to unrelated contacts');

// Scenario 7: Multi-year reused campaign #416 filtered by year 2026 excludes 2025 contact #201!
$c416_2026 = evyExecuteCampaignsContacts(['campanha_id' => 416, 'ano' => 2026, 'deduplicar' => false, 'as_of' => $fixedNow], $op, $secret);
sAssert($c416_2026['total_matching'] === 4, 'S7: #416 filtered by ano=2026 excludes 2025 contact #201 (4 contacts in 2026)');
$c416_2025 = evyExecuteCampaignsContacts(['campanha_id' => 416, 'ano' => 2025, 'as_of' => $fixedNow], $op, $secret);
sAssert($c416_2025['total_matching'] === 1 && $c416_2025['rows'][0]['nome'] === 'Contato 416 em 2025', 'S7b: #416 filtered by ano=2025 returns only the 2025 contact');

// Scenario 8: BRT Year Boundary on #293 (2024-12-31 23:59:59 in 2024, 2025-01-01 00:00:00 in 2025)
$c293_2024 = evyExecuteCampaignsContacts(['campanha_id' => 293, 'ano' => 2024, 'as_of' => $fixedNow], $op, $secret);
$c293_2025 = evyExecuteCampaignsContacts(['campanha_id' => 293, 'ano' => 2025, 'as_of' => $fixedNow], $op, $secret);
$phones2024 = array_column($c293_2024['rows'], 'whatsapp');
$phones2025 = array_column($c293_2025['rows'], 'whatsapp');
sAssert(in_array('+5548999990008', $phones2024, true) && !in_array('+5548999990011', $phones2024, true), 'S8: BRT 2024-12-31 23:59:59 is inside 2024 and 2025-01-01 00:00:00 is excluded');
sAssert($phones2025 === ['+5548999990011'], 'S8b: BRT 2025-01-01 00:00:00 is inside 2025');

// Scenario 9: Leads entered TODAY (hoje=true) + landline handling
$todayRes = evyExecuteCampaignsContacts(['hoje' => true, 'as_of' => $fixedNow], $op, $secret);
sAssert($todayRes['returned_count'] === 2, 'S9: hoje=true returns both leads registered on 2026-11-30 BRT (mobile + landline)');
$todayPhones = array_column($todayRes['rows'], 'whatsapp');
sAssert(in_array('+5548999990044', $todayPhones, true) && in_array('+554832345678', $todayPhones, true), 'S9b: Preserves both mobile and landline E.164');

// Scenario 10–14: Proposal 1:1 reconciliation, canary exclusion, unmaterialized encrypted intent, provider_recipient mismatch, delivery proof
$prop2026 = evyExecuteCampaignsProposals(['ano' => 2026, 'deduplicar' => false, 'formato' => 'auditoria', 'as_of' => $fixedNow], $op, $secret);
$byEventPhone = [];
foreach ($prop2026['rows'] as $row) {
    $byEventPhone[$row['whatsapp'] ?? ('no_phone:' . ($row['request_id'] ?? 'x'))][] = $row;
}
// Contact #202 + Dispatch #501 + Intent #601 + Click #701 MUST reconcile to 1 event (with origin='natal_click', delivery='read_confirmed')!
// Plus contact #203 (resend) = 2 rows total for +5548999990001 when deduplicar=false!
sAssert(count($byEventPhone['+5548999990001'] ?? []) === 2, 'S10: 1:1 reconciliation merges intent+dispatch+click+contact #202 into 1 event (+ resend #203 = 2 total, NOT 5!)');
$reconciled202 = array_values(array_filter($byEventPhone['+5548999990001'], static fn ($r): bool => $r['request_id'] === 'req-501'))[0] ?? null;
sAssert($reconciled202 !== null && $reconciled202['origem'] === 'natal_click' && $reconciled202['envio_estado'] === 'read_confirmed', 'S11: Reconciled event tracks factual origin natal_click and read_confirmed on stage #716');
sAssert($reconciled202['etapa_inicial_aceita'] === true, 'S11b: Stage-01 revision #716 resolved via campaign_contact_stage_runs');

// Canary #206 excluded by default, included when incluir_canarios=true
sAssert(!isset($byEventPhone['+5548999990098']), 'S12: Production canary excluded by default');
$propWithCanary = evyExecuteCampaignsProposals(['ano' => 2026, 'incluir_canarios' => true, 'deduplicar' => false, 'as_of' => $fixedNow], $op, $secret);
sAssert(in_array('+5548999990098', array_column($propWithCanary['rows'], 'whatsapp'), true), 'S12b: Production canary visible when incluir_canarios=true');

// Unmaterialized intent #602 present without leaking raw cipher text
$unmat = array_values(array_filter($prop2026['rows'], static fn ($r): bool => ($r['request_id'] ?? null) === 'req-602'))[0] ?? null;
sAssert($unmat !== null && $unmat['intent_state'] === 'pending' && !str_contains(json_encode($unmat), 'ENSURENOTLEAKED'), 'S13: Unmaterialized intent included safely without leaking raw encrypted payload');

// Shared phone (#204) + provider_recipient mismatch
$sharedRow = ($byEventPhone['+5548999990005'] ?? [])[0] ?? null;
sAssert($sharedRow !== null && $sharedRow['telefone_compartilhado'] === true && $sharedRow['identidade_status'] === 'ambiguous_shared_phone', 'S14: Shared phone flagged ambiguous_shared_phone and never merged');
sAssert($sharedRow['recipient_match'] === 'mismatch' && $sharedRow['envio_estado'] === 'recipient_mismatch', 'S15: Provider recipient mismatch rejected (never falsely marked delivered)');

// 8/9-digit legacy variant (#205 vs customer #7)
$varRow = ($byEventPhone['+5548999990007'] ?? [])[0] ?? null;
sAssert($varRow !== null && $varRow['identidade_status'] === 'legacy_variant_candidate_unconfirmed' && $varRow['cliente_uuid'] === null, 'S16: 8/9-digit variant is candidate only, NOT automatic verified identity');

// Scenario 17–21: "Recebeu proposta em 2024 e NÃO comprou Natal em 2026" (strict 3-state!)
$p2024NotNatal2026 = evyExecuteCampaignsProposals([
    'ano' => 2024,
    'comprou' => false,
    'comprou_no_ano' => 2026,
    'escopo_compra' => 'natal',
    'as_of' => $fixedNow,
], $op, $secret);
$notNatalPhones = array_column($p2024NotNatal2026['rows'], 'whatsapp');
// Expect: Cust 2 (no orders), Cust 3 (aborted Natal order!), Cust 4 (bought Dia das Maes, NOT Natal!), Cust 8 (no orders, opt-out)
// MUST EXCLUDE: Cust 1 (bought Natal 2026), Contact #105 (unknown customer -> purchased=null, NEVER falsely classified as non-buyer!)
sAssert(in_array('+5548999990002', $notNatalPhones, true), 'S17: Verified non-buyer included');
sAssert(in_array('+5548999990003', $notNatalPhones, true), 'S18: Aborted Natal 2026 order still classified as non-buyer');
sAssert(in_array('+5548999990004', $notNatalPhones, true), 'S19: Dia das Maes buyer classified as non-buyer under escopo_compra=natal');
sAssert(!in_array('+5548999990001', $notNatalPhones, true), 'S20: Verified Natal 2026 buyer excluded from comprou=false');
sAssert(!in_array('+5548999990099', $notNatalPhones, true), 'S21: Unknown identity (null) NEVER falsely included in comprou=false');

// Under escopo_compra='qualquer_produto', Customer 4 IS a buyer in 2026!
$p2024NotAny2026 = evyExecuteCampaignsProposals([
    'ano' => 2024,
    'comprou' => false,
    'comprou_no_ano' => 2026,
    'escopo_compra' => 'qualquer_produto',
    'as_of' => $fixedNow,
], $op, $secret);
sAssert(!in_array('+5548999990004', array_column($p2024NotAny2026['rows'], 'whatsapp'), true), 'S22: Dia das Maes buyer excluded from comprou=false under escopo_compra=qualquer_produto');

// Opt-out filter (elegivel_marketing=true excludes Customer 8!)
$p2024Eligible = evyExecuteCampaignsProposals([
    'ano' => 2024,
    'comprou' => false,
    'comprou_no_ano' => 2026,
    'escopo_compra' => 'natal',
    'elegivel_marketing' => true,
    'as_of' => $fixedNow,
], $op, $secret);
$eligPhones = array_column($p2024Eligible['rows'], 'whatsapp');
sAssert(!in_array('+5548999990008', $eligPhones, true) && in_array('+5548999990002', $eligPhones, true), 'S23: Active opt-out excluded by elegivel_marketing=true');

// Pre-2026-08-13 delivery honesty on 2024 proposal
$p2024All = evyExecuteCampaignsProposals(['ano' => 2024, 'as_of' => $fixedNow], $op, $secret);
$row2024Ana = array_values(array_filter($p2024All['rows'], static fn ($r): bool => $r['whatsapp'] === '+5548999990001'))[0] ?? null;
sAssert($row2024Ana !== null && $row2024Ana['envio_estado'] === 'unknown' && $p2024All['coverage'] === 'partial', 'S24: Pre-2026-08-13 legacy stage contact reports delivery unknown and coverage partial');

// Scenario 25–29: Dedupe before limit, latest 200 unique, >1,050 rows full cursor walk, timestamp ties, concurrent insert stability!
$bulkPage1 = evyExecuteCampaignsContacts([
    'campanha_id' => 600,
    'limite' => 200,
    'todos' => true,
    'ordenacao' => 'mais_recentes',
    'as_of' => $fixedNow,
], $op, $secret);
sAssert($bulkPage1['total_matching'] === 1060 && $bulkPage1['total_unique'] === 1050, 'S25: Dedupe BEFORE limit reduces 1,060 raw rows to 1,050 unique contacts');
sAssert($bulkPage1['returned_count'] === 200 && $bulkPage1['has_more'] === true && $bulkPage1['next_cursor'] !== null, 'S26: Latest 200 unique returns full 200-row page with cursor');
sAssert(in_array('result_exceeds_single_chat_page_use_cursor_or_crm_campanhas_exportar_contatos', $bulkPage1['warnings'], true), 'S27: todos=true >200 warns and points to cursor/export');

// Insert a concurrent row AFTER page 1 with created_at > as_of!
$db::table('campaign_scheduled_contacts')->insert([
    'id' => 99999,
    'campaign_scheduled_id' => 6001,
    'lead_id' => null,
    'name' => 'Concurrent Insert After Snapshot',
    'whatsapp' => '48980009999',
    'status' => 'scheduled',
    'created_at' => '2026-11-30 15:05:00', // AFTER fixedNow!
]);

// Walk ALL remaining pages using next_cursor (timestamp ties + concurrent insert!)
$visitedPhones = array_column($bulkPage1['rows'], 'whatsapp');
$cur = $bulkPage1['next_cursor'];
$pages = 1;
while ($cur !== null && $pages < 20) {
    $pages++;
    $next = evyExecuteCampaignsContacts([
        'campanha_id' => 600,
        'limite' => 200,
        'ordenacao' => 'mais_recentes',
        'cursor' => $cur,
        'as_of' => '2026-11-30 16:00:00', // Later wall clock, but cursor anchors as_of!
    ], $op, $secret);
    foreach ($next['rows'] as $r) {
        $visitedPhones[] = $r['whatsapp'];
    }
    $cur = $next['next_cursor'];
}
sAssert($pages === 6 && count($visitedPhones) === 1050 && count(array_unique($visitedPhones)) === 1050, 'S28: Full cursor walk across 1,050 unique rows with timestamp ties visits EVERY unique contact with zero duplicates and zero drops');
sAssert(!in_array('+5548980009999', $visitedPhones, true), 'S29: Concurrent insert after snapshot as_of does NOT shift or leak into active cursor walk');

// Cross-operator cursor rejection on live query
sAssertThrows(
    static fn () => evyExecuteCampaignsContacts(['campanha_id' => 600, 'limite' => 200, 'ordenacao' => 'mais_recentes', 'cursor' => $bulkPage1['next_cursor']], '99', $secret),
    'campaign_cursor_operator_mismatch',
    'S30: Cross-operator cursor rejected in campaign query'
);

// Scenario 31–33: Tool D statistics (multi-year proposals comparison + campaigns ranking + city sparsity warning)
$statsYears = evyExecuteCampaignsStatistics([
    'fonte' => 'propostas',
    'agrupar_por' => 'ano',
    'anos' => [2024, 2025, 2026],
    'as_of' => $fixedNow,
]);
sAssert($statsYears['source'] === 'CRM_UNIVERSAL_CAMPAIGN_STATS_READ_ONLY' && $statsYears['group_by'] === 'ano', 'S31: Multi-year proposal statistics works');
$yrKeys = array_column($statsYears['rows'], 'group_key');
sAssert(in_array('2024', $yrKeys, true) && in_array('2025', $yrKeys, true) && in_array('2026', $yrKeys, true), 'S31b: Contains 2024, 2025 and 2026 proposal buckets');
sAssert(isset($statsYears['summary']['observable_conversion']['denominator_definition']), 'S32: Explicit conversion denominator definition present');

$statsRank = evyExecuteCampaignsStatistics([
    'fonte' => 'campanhas',
    'agrupar_por' => 'campanha',
    'as_of' => $fixedNow,
]);
sAssert($statsRank['rows'][0]['group_key'] === '600', 'S33: Ranking puts campaign #600 (1,061 contacts) #1');

$statsCity = evyExecuteCampaignsStatistics([
    'fonte' => 'propostas',
    'agrupar_por' => 'cidade',
    'ano' => 2024,
    'as_of' => $fixedNow,
]);
sAssert($statsCity['group_by'] === 'cidade' && count($statsCity['rows']) >= 2, 'S34: City grouping works honestly with unknown city bucket');

// Scenario 35 & 39: Graceful partial coverage when optional table is absent
$schema::drop('proposal_group_intents');
$partialRes = evyExecuteCampaignsProposals(['ano' => 2026, 'as_of' => $fixedNow], $op, $secret);
sAssert($partialRes['returned_count'] > 0 && ($partialRes['coverage_by_source']['proposal_group_intents'] ?? '') === 'unavailable', 'S39: Missing optional table degrades gracefully with honest coverage_by_source=unavailable');

fwrite(STDOUT, sprintf("campaign-engine-scenarios: %d passed, %d failed\n", $passed, $failed));
exit($failed > 0 ? 1 : 0);
