<?php

namespace Modules\Quotes\Tests\Feature;

use Filament\Actions\Testing\TestAction;
use Illuminate\Support\Arr;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Modules\Clients\Models\Relation;
use Modules\Core\Enums\NumberingType;
use Modules\Core\Models\NoteTemplate;
use Modules\Core\Models\Numbering;
use Modules\Core\Models\TaxRate;
use Modules\Core\Tests\AbstractCompanyPanelTestCase;
use Modules\Products\Models\Product;
use Modules\Products\Models\ProductCategory;
use Modules\Products\Models\ProductUnit;
use Modules\Quotes\Enums\QuoteStatus;
use Modules\Quotes\Filament\Company\Resources\Quotes\Pages\CreateQuote;
use Modules\Quotes\Filament\Company\Resources\Quotes\Pages\EditQuote;
use Modules\Quotes\Filament\Company\Resources\Quotes\Pages\ListQuotes;
use Modules\Quotes\Models\Quote;
use Modules\Quotes\Services\QuoteService;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\Test;

#[CoversClass(ListQuotes::class)]
class QuotesTest extends AbstractCompanyPanelTestCase
{
    # region smoke
    #[Test]
    #[Group('smoke')]
    /**
     * @payload ['quote_number' => 'Q-0001']
     */
    public function it_lists_quotes(): void
    {
        /* Arrange */
        $company  = $this->company;
        $user     = $this->user;
        $prospect = Relation::factory()->for($this->company)->prospect()->create();

        $quote = Quote::factory()
            ->for($this->company)
            ->create([
                'quote_number' => 'Q-0001',
                'prospect_id'  => $prospect->id,
                'user_id'      => $user->id,
                'quoted_at'    => now()->format('Y-m-d'),
            ]);

        /* Act */
        $component = Livewire::actingAs($user)
            ->test(ListQuotes::class);

        /* Assert */
        $component->assertSuccessful();
        $this->assertDatabaseHas('quotes', [
            'quote_number' => 'Q-0001',
        ]);
    }
    # endregion

    # region modals
    #[Test]
    #[Group('crud')]
    public function it_creates_a_quote_through_a_modal(): void
    {
        /* Arrange */
        $prospect      = Relation::factory()->for($this->company)->prospect()->create();
        $documentGroup = Numbering::factory()->for($this->company)->state(['type' => NumberingType::QUOTE->value])->create();

        $taxRate         = TaxRate::factory()->for($this->company)->create();
        $productCategory = ProductCategory::factory()->for($this->company)->create();
        $productUnit     = ProductUnit::factory()->for($this->company)->create();
        $product         = Product::factory()->for($this->company)->create([
            'category_id'   => $productCategory->id,
            'unit_id'       => $productUnit->id,
            'tax_rate_id'   => $taxRate->id,
            'tax_rate_2_id' => null,
        ]);

        $payload = [
            'quote_number'           => 'Q-0001',
            'prospect_id'            => $prospect->id,
            'numbering_id'           => $documentGroup->id,
            'quote_status'           => QuoteStatus::DRAFT->value,
            'quoted_at'              => now()->format('Y-m-d'),
            'quote_expires_at'       => now()->addDays(30)->format('Y-m-d'),
            'quote_discount_amount'  => 0.0000,
            'quote_discount_percent' => 0.0000,
            'quote_tax_total'        => 60,
            'quote_item_subtotal'    => 300,
            'quote_total'            => 360,
            'quoteItems'             => [
                [
                    'product_id'      => $product->id,
                    'product_unit_id' => $productUnit->id,
                    'item_name'       => 'Design',
                    'quantity'        => 2,
                    'price'           => 150,
                    'subtotal'        => 300,
                    'total'           => 300,
                ],
            ],
        ];

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(ListQuotes::class, ['tenant' => Str::lower($this->company->search_code)])
            ->mountAction('create')
            ->fillForm($payload)
            ->callMountedAction();

        /* Assert */
        $component->assertHasNoFormErrors();

        // Patch date fields for DB assertion
        $dbPayload = Arr::except($payload, [
            'quoteItems', 'quote_total', 'quote_item_subtotal',
            'quote_tax_total', 'quote_discount_amount', 'quote_discount_percent',
        ]);
        if (isset($dbPayload['quoted_at'])) {
            $dbPayload['quoted_at'] = $dbPayload['quoted_at'] . ' 00:00:00';
        }
        if (isset($dbPayload['quote_expires_at'])) {
            $dbPayload['quote_expires_at'] = $dbPayload['quote_expires_at'] . ' 00:00:00';
        }
        $this->assertDatabaseHas('quotes', $dbPayload);

        // Regression guard for the add_default_to_quote_discount_percent
        // migration: quote_discount_percent is ->dehydrated(false) on the
        // form, so the user's 0.0000 in $payload never reaches the DB — the
        // NOT NULL column is filled purely by the schema default this
        // migration added. FormDbConstraintAuditTest can't catch a revert
        // here (it early-returns on a non-dehydrated field), so assert it.
        $this->assertSame(0.0, (float) Quote::query()->latest('id')->value('quote_discount_percent'));
    }

    #[Test]
    #[Group('crud')]
    /**
     * @payload missing: prospect_id
     * {
     *   "quote_status": "draft",
     *   "quoted_at": "2025-05-10",
     *   "quote_expires_at": "2025-06-09"
     * }
     */
    public function it_fails_to_create_a_quote_through_a_modal_without_required_prospect(): void
    {
        /* Arrange */
        $documentGroup = Numbering::factory()->for($this->company)->state(['type' => NumberingType::QUOTE->value])->create();

        $taxRate         = TaxRate::factory()->for($this->company)->create();
        $productCategory = ProductCategory::factory()->for($this->company)->create();
        $productUnit     = ProductUnit::factory()->for($this->company)->create();
        $product         = Product::factory()->for($this->company)->create([
            'category_id'   => $productCategory->id,
            'unit_id'       => $productUnit->id,
            'tax_rate_id'   => $taxRate->id,
            'tax_rate_2_id' => null,
        ]);

        $payload = [
            'numbering_id'        => $documentGroup->id,
            'quote_status'        => QuoteStatus::DRAFT->value,
            'quoted_at'           => now()->format('Y-m-d'),
            'quote_expires_at'    => now()->addDays(30)->format('Y-m-d'),
            'quote_item_subtotal' => 0,
            'quote_tax_total'     => 0,
            'quote_total'         => 0,
            'quoteItems'          => [
                [
                    'product_id' => $product->id,
                    'quantity'   => 1,
                    'price'      => 0,
                    'subtotal'   => 0,
                    'total'      => 0,
                ],
            ],
        ];

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(ListQuotes::class)
            ->mountAction('create')
            ->fillForm($payload)
            ->callMountedAction();

        /* Assert */
        $component->assertHasFormErrors(['prospect_id' => 'required']);
        $this->assertDatabaseMissing('quotes', Arr::except($payload, ['quoteItems']));
    }

    #[Test]
    #[Group('crud')]
    /**
     * @payload missing: quote_number
     * {
     *   "prospect_id": 1,
     *   "quote_status": "draft",
     *   "quote_discount_percent": 5,
     *   "quote_item_subtotal": 200,
     *   "quote_tax_total": 40,
     *   "quote_total": 240
     * }
     */
    public function it_fails_to_create_quote_through_a_modal_without_required_quote_number(): void
    {
        /* Arrange */
        $prospect = Relation::factory()
            ->for($this->company)
            ->create(['relation_type' => 'prospect']);

        $payload = [
            'prospect_id'  => $prospect->id,
            'quote_status' => QuoteStatus::DRAFT->value,
            'quote_total'  => 120.00,
        ];

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(ListQuotes::class, ['tenant' => Str::lower($this->company->search_code)])
            ->mountAction('create')
            ->fillForm($payload)
            ->callMountedAction();

        /* Assert */
        $component->assertHasFormErrors(['quote_number']);
    }

    #[Test]
    #[Group('crud')]
    public function it_fails_to_create_quote_through_a_modal_without_required_quote_status(): void
    {
        /* Arrange */
        $prospect = Relation::factory()->for($this->company)->create(['relation_type' => 'prospect']);

        $payload = [
            'prospect_id'            => $prospect->id,
            'quote_number'           => 'Q-2025-004',
            'quote_discount_percent' => 5,
            'quote_item_subtotal'    => 100,
            'quote_tax_total'        => 20,
            'quote_total'            => 120,
        ];

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(ListQuotes::class, ['tenant' => Str::lower($this->company->search_code)])
            ->mountAction('create')
            ->fillForm($payload)
            ->callMountedAction();

        /* Assert */
        $component->assertHasFormErrors(['quote_status']);
    }

    #[Test]
    #[Group('crud')]
    #[Group('failing')]
    public function it_fails_to_create_quote_through_a_modal_without_required_quote_discount_percent(): void
    {
        $this->markTestSkipped('quote_discount_percent is nullable/dehydrated(false) — no required validation; computed by QuoteCalculator');
    }

    #[Test]
    #[Group('crud')]
    #[Group('failing')]
    public function it_fails_to_create_quote_through_a_modal_without_required_quote_item_subtotal(): void
    {
        $this->markTestSkipped('quote_item_subtotal is computed by QuoteCalculator — no standalone required validation');
    }

    #[Test]
    #[Group('crud')]
    #[Group('failing')]
    public function it_fails_to_create_quote_through_a_modal_without_required_quote_tax_total(): void
    {
        $this->markTestSkipped('quote_tax_total is computed by QuoteCalculator — no standalone required validation');
    }

    #[Test]
    #[Group('crud')]
    #[Group('failing')]
    public function it_fails_to_create_quote_through_a_modal_without_required_quote_total(): void
    {
        $this->markTestSkipped('quote_total is computed by QuoteCalculator — no standalone required validation');
    }

    #[Test]
    #[Group('crud')]
    /**
     * @payload missing: quote_status
     * {
     *   "prospect_id": 1,
     *   "quote_number": "Q-2025-01",
     *   "quote_discount_percent": 5,
     *   "quote_item_subtotal": 200,
     *   "quote_tax_total": 40,
     *   "quote_total": 240
     * }
     */
    public function it_updates_a_quote_through_a_modal(): void
    {
        /* Arrange */
        $prospect      = Relation::factory()->for($this->company)->prospect()->create();
        $documentGroup = Numbering::factory()->for($this->company)->state(['type' => NumberingType::QUOTE->value])->create();

        $quote = Quote::factory()
            ->for($this->company)
            ->create([
                'quote_number'           => 'Q-0001',
                'prospect_id'            => $prospect->id,
                'numbering_id'           => $documentGroup->id,
                'user_id'                => $this->user->id,
                'quote_status'           => QuoteStatus::DRAFT->value,
                'quoted_at'              => now()->format('Y-m-d'),
                'quote_expires_at'       => now()->addDays(30)->format('Y-m-d'),
                'quote_discount_amount'  => 0.0000,
                'quote_discount_percent' => 0.0000,
                'quote_tax_total'        => 60,
                'quote_item_subtotal'    => 300,
                'quote_total'            => 360,
            ]);

        $payload = ['quote_status' => QuoteStatus::SENT];

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(ListQuotes::class, ['record' => $quote->id])
            ->mountAction(TestAction::make('edit')->table($quote), $payload)
            ->fillForm($payload)
            ->callMountedAction();

        /* Assert */
        $component
            ->assertSuccessful()
            ->assertHasNoErrors();

        $this->assertDatabaseHas('quotes', [
            'id'           => $quote->id,
            'quote_status' => QuoteStatus::SENT->value,
        ]);
    }

    #[Test]
    #[Group('crud')]
    public function it_persists_a_changed_numbering_id_on_update(): void
    {
        /* Arrange */
        (new \Modules\Core\Database\Seeders\PermissionsSeeder())->run();
        (new \Modules\Core\Database\Seeders\RolesSeeder())->run();
        $this->user->assignRole(\Modules\Core\Enums\UserRole::CUSTOMER_ADMIN->value);

        $prospect     = Relation::factory()->for($this->company)->prospect()->create();
        $oldNumbering = Numbering::factory()->for($this->company)->state(['type' => NumberingType::QUOTE->value])->create();
        $newNumbering = Numbering::factory()->for($this->company)->state(['type' => NumberingType::QUOTE->value])->create();

        $quote = Quote::factory()->for($this->company)->create([
            'quote_number'     => 'Q-987654',
            'prospect_id'      => $prospect->id,
            'numbering_id'     => $oldNumbering->id,
            'user_id'          => $this->user->id,
            'quote_status'     => QuoteStatus::DRAFT->value,
            'quoted_at'        => '2025-05-10',
            'quote_expires_at' => '2025-06-09',
        ]);

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(EditQuote::class, ['record' => $quote->id])
            ->fillForm(['numbering_id' => $newNumbering->id])
            ->call('save');

        /* Assert */
        $component
            ->assertSuccessful()
            ->assertHasNoErrors();

        $this->assertDatabaseHas('quotes', ['id' => $quote->id, 'numbering_id' => $newNumbering->id]);
    }

    #[Test]
    #[Group('crud')]
    public function it_persists_the_notes_field_on_update(): void
    {
        /* Arrange */
        (new \Modules\Core\Database\Seeders\PermissionsSeeder())->run();
        (new \Modules\Core\Database\Seeders\RolesSeeder())->run();
        $this->user->assignRole(\Modules\Core\Enums\UserRole::CUSTOMER_ADMIN->value);

        $prospect  = Relation::factory()->for($this->company)->prospect()->create();
        $numbering = Numbering::factory()->for($this->company)->state(['type' => NumberingType::QUOTE->value])->create();

        $quote = Quote::factory()->for($this->company)->create([
            'quote_number'     => 'Q-987654',
            'prospect_id'      => $prospect->id,
            'numbering_id'     => $numbering->id,
            'user_id'          => $this->user->id,
            'quote_status'     => QuoteStatus::DRAFT->value,
            'quoted_at'        => '2025-05-10',
            'quote_expires_at' => '2025-06-09',
            'summary'          => null,
        ]);

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(EditQuote::class, ['record' => $quote->id])
            ->fillForm(['notes' => 'Payment due Net 30.'])
            ->call('save');

        /* Assert */
        $component
            ->assertSuccessful()
            ->assertHasNoErrors();

        $this->assertDatabaseHas('quotes', ['id' => $quote->id, 'summary' => 'Payment due Net 30.']);
    }

    #[Test]
    #[Group('crud')]
    public function it_allows_clearing_the_notes_field_back_to_null_on_update(): void
    {
        /* Arrange */
        (new \Modules\Core\Database\Seeders\PermissionsSeeder())->run();
        (new \Modules\Core\Database\Seeders\RolesSeeder())->run();
        $this->user->assignRole(\Modules\Core\Enums\UserRole::CUSTOMER_ADMIN->value);

        $prospect  = Relation::factory()->for($this->company)->prospect()->create();
        $numbering = Numbering::factory()->for($this->company)->state(['type' => NumberingType::QUOTE->value])->create();

        $quote = Quote::factory()->for($this->company)->create([
            'quote_number'     => 'Q-987654',
            'prospect_id'      => $prospect->id,
            'numbering_id'     => $numbering->id,
            'user_id'          => $this->user->id,
            'quote_status'     => QuoteStatus::DRAFT->value,
            'quoted_at'        => '2025-05-10',
            'quote_expires_at' => '2025-06-09',
            'summary'          => 'Old note.',
        ]);

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(EditQuote::class, ['record' => $quote->id])
            ->fillForm(['notes' => null])
            ->call('save');

        /* Assert */
        $component
            ->assertSuccessful()
            ->assertHasNoErrors();

        $this->assertDatabaseHas('quotes', ['id' => $quote->id, 'summary' => null]);
    }

    #[Test]
    #[Group('crud')]
    #[Group('slow')]
    public function it_inserts_a_note_template_into_the_quote_notes_field(): void
    {
        /* Arrange */
        $prospect = Relation::factory()->for($this->company)->prospect()->create();
        $quote    = Quote::factory()->for($this->company)->create([
            'prospect_id' => $prospect->id,
            'user_id'     => $this->user->id,
            'notes'       => null,
        ]);
        $template = NoteTemplate::factory()->for($this->company)->create([
            'template_title' => 'SEO Terms',
            'template_body'  => 'Payment due Net 30.',
        ]);

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(EditQuote::class, ['record' => $quote->id])
            ->callFormComponentAction('notes', 'insert_note_template_notes', [
                'note_template_id' => $template->id,
                'replace_content'  => true,
            ]);

        /* Assert */
        $component->assertFormSet(['notes' => 'Payment due Net 30.']);
    }
    # endregion

    # region crud
    #[Test]
    #[Group('crud')]
    /**
     * @payload
     * {
     *   "quote_number": "Q-2025-001"
     * }
     */
    public function it_creates_a_quote(): void
    {
        /* Arrange */
        $prospect      = Relation::factory()->for($this->company)->prospect()->create();
        $documentGroup = Numbering::factory()->for($this->company)->state(['type' => NumberingType::QUOTE->value])->create();

        $taxRate         = TaxRate::factory()->for($this->company)->create();
        $productCategory = ProductCategory::factory()->for($this->company)->create();
        $productUnit     = ProductUnit::factory()->for($this->company)->create();
        $product         = Product::factory()->for($this->company)->create([
            'category_id'   => $productCategory->id,
            'unit_id'       => $productUnit->id,
            'tax_rate_id'   => $taxRate->id,
            'tax_rate_2_id' => null,
        ]);

        $payload = [
            'quote_number'           => 'Q-0001',
            'prospect_id'            => $prospect->id,
            'numbering_id'           => $documentGroup->id,
            'quote_status'           => QuoteStatus::DRAFT->value,
            'quoted_at'              => now()->format('Y-m-d'),
            'quote_expires_at'       => now()->addDays(30)->format('Y-m-d'),
            'quote_discount_amount'  => 0.0000,
            'quote_discount_percent' => 0.0000,
            'quote_tax_total'        => 60,
            'quote_item_subtotal'    => 300,
            'quote_total'            => 360,
            'quoteItems'             => [
                [
                    'product_id'      => $product->id,
                    'product_unit_id' => $productUnit->id,
                    'item_name'       => 'Design',
                    'quantity'        => 2,
                    'price'           => 150,
                    'subtotal'        => 300,
                    'total'           => 300,
                ],
            ],
        ];

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(CreateQuote::class)
            ->fillForm($payload)
            ->call('create')
            ->assertHasNoFormErrors();

        /* Assert */
        $component
            ->assertHasNoErrors();

        // Patch date fields for DB assertion
        $dbPayload = Arr::except($payload, [
            'quoteItems', 'quote_total', 'quote_item_subtotal',
            'quote_tax_total', 'quote_discount_amount', 'quote_discount_percent',
        ]);
        if (isset($dbPayload['quoted_at'])) {
            $dbPayload['quoted_at'] = $dbPayload['quoted_at'] . ' 00:00:00';
        }
        if (isset($dbPayload['quote_expires_at'])) {
            $dbPayload['quote_expires_at'] = $dbPayload['quote_expires_at'] . ' 00:00:00';
        }
        $this->assertDatabaseHas('quotes', $dbPayload);

        // Regression guard for the add_default_to_quote_discount_percent
        // migration: quote_discount_percent is ->dehydrated(false) on the
        // form, so the user's 0.0000 in $payload never reaches the DB — the
        // NOT NULL column is filled purely by the schema default this
        // migration added. FormDbConstraintAuditTest can't catch a revert
        // here (it early-returns on a non-dehydrated field), so assert it.
        $this->assertSame(0.0, (float) Quote::query()->latest('id')->value('quote_discount_percent'));
    }

    #[Test]
    #[Group('crud')]
    public function it_persists_the_notes_field_on_create(): void
    {
        /* Arrange */
        $prospect      = Relation::factory()->for($this->company)->prospect()->create();
        $documentGroup = Numbering::factory()->for($this->company)->state(['type' => NumberingType::QUOTE->value])->create();

        $payload = [
            'quote_number'           => 'Q-0002',
            'prospect_id'            => $prospect->id,
            'numbering_id'           => $documentGroup->id,
            'quote_status'           => QuoteStatus::DRAFT->value,
            'quoted_at'              => now()->format('Y-m-d'),
            'quote_expires_at'       => now()->addDays(30)->format('Y-m-d'),
            'quote_discount_amount'  => 0.0000,
            'quote_discount_percent' => 0.0000,
            'quote_tax_total'        => 0,
            'quote_item_subtotal'    => 0,
            'quote_total'            => 0,
            'notes'                  => 'Created via test',
        ];

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(CreateQuote::class)
            ->fillForm($payload)
            ->call('create')
            ->assertHasNoFormErrors();

        /* Assert */
        $component->assertHasNoErrors();

        $this->assertDatabaseHas('quotes', [
            'quote_number' => 'Q-0002',
            'summary'      => 'Created via test',
        ]);
    }

    #[Test]
    #[Group('crud')]
    /**
     * @payload missing: prospect_id
     * {
     *   "quote_number": "Q-2025-01",
     *   "quote_status": "draft",
     *   "quote_discount_percent": 5,
     *   "quote_item_subtotal": 200,
     *   "quote_tax_total": 40,
     *   "quote_total": 240
     * }
     */
    public function it_fails_to_create_quote_without_required_prospect(): void
    {
        /* Arrange */
        $payload = [
            'quote_number' => 'Q-9999',
            'quote_date'   => '2024-10-01',
            'customer_id'  => null,
        ];

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(CreateQuote::class)
            ->fillForm($payload)
            ->call('create');

        /* Assert */
        $component->assertHasFormErrors(['prospect_id']);
    }

    #[Test]
    #[Group('crud')]
    /**
     * @payload missing: quote_number
     * {
     *   "prospect_id": 1,
     *   "quote_status": "draft",
     *   "quote_discount_percent": 5,
     *   "quote_item_subtotal": 200,
     *   "quote_tax_total": 40,
     *   "quote_total": 240
     * }
     */
    public function it_fails_to_create_quote_without_required_quote_number(): void
    {
        /* Arrange */
        $prospect = Relation::factory()->for($this->company)->create(['relation_type' => 'prospect']);

        $payload = [
            'prospect_id'            => $prospect->id,
            'quote_status'           => QuoteStatus::DRAFT,
            'quote_discount_percent' => 5,
            'quote_item_subtotal'    => 100,
            'quote_tax_total'        => 20,
            'quote_total'            => 120,
        ];

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(CreateQuote::class)
            ->fillForm($payload)
            ->call('create');

        /* Assert */
        $component->assertHasFormErrors(['quote_number']);
    }

    #[Test]
    #[Group('crud')]
    /**
     * @payload missing: quote_status
     * {
     *   "prospect_id": 1,
     *   "quote_number": "Q-2025-01",
     *   "quote_discount_percent": 5,
     *   "quote_item_subtotal": 200,
     *   "quote_tax_total": 40,
     *   "quote_total": 240
     * }
     */
    public function it_fails_to_create_quote_without_required_quote_status(): void
    {
        /* Arrange */
        $prospect = Relation::factory()->for($this->company)->create(['relation_type' => 'prospect']);

        $payload = [
            'prospect_id'            => $prospect->id,
            'quote_number'           => 'Q-2025-004',
            'quote_discount_percent' => 5,
            'quote_item_subtotal'    => 100,
            'quote_tax_total'        => 20,
            'quote_total'            => 120,
        ];

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(CreateQuote::class)
            ->fillForm($payload)
            ->call('create');

        /* Assert */
        $component->assertHasFormErrors(['quote_status']);
    }

    #[Test]
    #[Group('crud')]
    #[Group('failing')]
    public function it_fails_to_create_quote_without_required_quote_discount_percent(): void
    {
        $this->markTestSkipped('quote_discount_percent is nullable/dehydrated(false) — no required validation; computed by QuoteCalculator');
    }

    #[Test]
    #[Group('crud')]
    #[Group('failing')]
    public function it_fails_to_create_quote_without_required_quote_item_subtotal(): void
    {
        $this->markTestSkipped('quote_item_subtotal is computed by QuoteCalculator — no standalone required validation');
    }

    #[Test]
    #[Group('crud')]
    #[Group('failing')]
    public function it_fails_to_create_quote_without_required_quote_tax_total(): void
    {
        $this->markTestSkipped('quote_tax_total is computed by QuoteCalculator — no standalone required validation');
    }

    #[Test]
    #[Group('crud')]
    #[Group('failing')]
    public function it_fails_to_create_quote_without_required_quote_total(): void
    {
        $this->markTestSkipped('quote_total is computed by QuoteCalculator — no standalone required validation');
    }
    # endregion

    # region multi-tenancy
    #[Test]
    #[Group('multi-tenancy')]
    public function it_only_returns_quotes_belonging_to_the_current_tenant(): void
    {
        /* Arrange */
        $companyB = \Modules\Core\Models\Company::factory()->create();
        $quoteA   = Quote::factory()->for($this->company)->create(['quote_number' => 'Q-TENANT-A']);
        $quoteB   = Quote::factory()->for($companyB)->create(['quote_number' => 'Q-TENANT-B']);

        /* Act — authenticate as Company A user; global scope filters to Company A */
        $this->actingAs($this->user);

        /* Assert */
        $this->assertDatabaseHas('quotes', ['id' => $quoteA->id]);
        $this->assertDatabaseHas('quotes', ['id' => $quoteB->id]);     // B is in the DB...
        $this->assertNotNull(Quote::find($quoteA->id));                // A is visible to tenant A
        $this->assertNull(Quote::find($quoteB->id));                   // B is NOT visible to tenant A
    }

    #[Test]
    #[Group('multi-tenancy')]
    public function it_only_lists_quotes_for_the_current_tenant(): void
    {
        /* Arrange */
        $companyB = \Modules\Core\Models\Company::factory()->create();

        Quote::factory()->for($this->company)->create(['quote_number' => 'Q-VISIBLE']);
        Quote::factory()->for($companyB)->create(['quote_number' => 'Q-HIDDEN']);

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(ListQuotes::class);

        /* Assert */
        $component->assertSuccessful();
        $component->assertSeeText('Q-VISIBLE');
        $this->assertDatabaseHas('quotes', ['quote_number' => 'Q-HIDDEN']);
        $component->assertDontSeeText('Q-HIDDEN');
    }
    # endregion

    # region spicy
    #[Test]
    #[Group('crud')]
    #[Group('failing')]
    public function it_shows_only_current_tenant_quotes_in_the_widget(): void
    {
        $this->markTestSkipped('No widget route is currently registered for quotes');
    }
    # endregion

    # region duplicate
    #[Test]
    #[Group('crud')]
    public function it_duplicates_a_quote(): void
    {
        /* Arrange */
        $prospect = Relation::factory()->for($this->company)->prospect()->create();
        $original = Quote::factory()->for($this->company)->create([
            'prospect_id'  => $prospect->id,
            'quote_number' => 'Q-ORIG-001',
            'quote_status' => QuoteStatus::SENT,
            'summary'      => 'Original summary',
        ]);

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(ListQuotes::class)
            ->mountAction(TestAction::make('duplicate')->table($original))
            ->callMountedAction();

        /* Assert */
        $component->assertSuccessful();
        $copy = Quote::query()
            ->where('company_id', $this->company->id)
            ->where('prospect_id', $prospect->id)
            ->where('quote_status', QuoteStatus::DRAFT)
            ->whereNot('id', $original->id)
            ->first();
        $this->assertNotNull($copy);
        $this->assertNull($copy->quote_number);
        $this->assertEquals('Original summary', $copy->summary);
    }

    #[Test]
    #[Group('crud')]
    public function it_copies_quote_items_when_duplicating(): void
    {
        /* Arrange */
        $prospect = Relation::factory()->for($this->company)->prospect()->create();
        $original = Quote::factory()->for($this->company)->create([
            'prospect_id'  => $prospect->id,
            'quote_number' => 'Q-ITEMS-001',
        ]);
        $itemCount = $original->quoteItems()->count();

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(ListQuotes::class)
            ->mountAction(TestAction::make('duplicate')->table($original))
            ->callMountedAction();

        /* Assert */
        $component->assertSuccessful();
        $copy = Quote::query()
            ->where('company_id', $this->company->id)
            ->whereNot('id', $original->id)
            ->latest('id')
            ->first();
        $this->assertNotNull($copy);
        $this->assertEquals($itemCount, $copy->quoteItems()->count());
    }
    # endregion

    # region item subtotals
    #[Test]
    #[Group('crud')]
    /**
     * @payload
     * {
     *   "quoteItems": [
     *     {"quantity": 2, "price": 150, "discount": 50},
     *     {"quantity": 1.333, "price": 9.99, "discount": 0},
     *     {"quantity": 1, "price": 10, "discount": 25}
     *   ]
     * }
     */
    public function it_stores_the_discounted_subtotal_of_every_item_on_create(): void
    {
        /* Arrange */
        $this->actingAs($this->user);

        $items = [
            ['item_name' => 'Design', 'quantity' => 2, 'price' => 150, 'discount' => 50],
            ['item_name' => 'Hosting', 'quantity' => 1.333, 'price' => 9.99, 'discount' => 0],
            ['item_name' => 'Free gift', 'quantity' => 1, 'price' => 10, 'discount' => 25],
        ];

        /* Act */
        $quote = app(QuoteService::class)->createQuote($this->quotePayload([
            'quoteItems' => array_map(fn (array $item): array => $item + $this->productKeys(), $items),
        ]));

        /* Assert */
        $this->assertSame(
            ['Design' => '250.0000', 'Hosting' => '13.3200', 'Free gift' => '0.0000'],
            $quote->quoteItems()->pluck('subtotal', 'item_name')->all()
        );
    }

    #[Test]
    #[Group('crud')]
    public function it_prints_the_discounted_item_subtotal_on_the_pdf(): void
    {
        /* Arrange */
        $this->actingAs($this->user);

        $service = app(QuoteService::class);
        $quote   = $service->createQuote($this->quotePayload([
            'quoteItems' => [
                ['item_name' => 'Design', 'quantity' => 2, 'price' => 150, 'discount' => 50] + $this->productKeys(),
            ],
        ]));

        /* Act */
        $html = $service->renderHtml($quote->fresh());

        /* Assert */
        $this->assertMatchesRegularExpression('/<td[^>]*>\s*Design\s*<\/td>.*?<\/tr>/s', $html);
        preg_match('/<td[^>]*>\s*Design\s*<\/td>.*?<\/tr>/s', $html, $row);
        preg_match_all('/<td[^>]*>\s*(.*?)\s*<\/td>/s', $row[0], $cells);
        $this->assertSame(['Design', '2', '150.00', '50.00', '250.00'], $cells[1]);
    }

    #[Test]
    #[Group('crud')]
    public function it_stores_the_item_subtotal_when_creating_through_the_form(): void
    {
        /* Arrange */
        $payload = $this->quotePayload([
            'quoteItems' => [
                ['quantity' => 3, 'price' => 40, 'discount' => 20] + $this->productKeys(),
            ],
        ]);

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(CreateQuote::class)
            ->fillForm($payload)
            ->call('create');

        /* Assert */
        $component->assertHasNoFormErrors();
        $this->assertSame('100.0000', Quote::query()->latest('id')->firstOrFail()->quoteItems()->sole()->subtotal);
    }

    #[Test]
    #[Group('crud')]
    public function it_updates_the_item_subtotal_when_an_item_is_edited(): void
    {
        /* Arrange */
        (new \Modules\Core\Database\Seeders\PermissionsSeeder())->run();
        (new \Modules\Core\Database\Seeders\RolesSeeder())->run();
        $this->user->assignRole(\Modules\Core\Enums\UserRole::CUSTOMER_ADMIN->value);

        $quote = Quote::factory()->for($this->company)->create(Arr::except($this->quotePayload(), ['quoteItems']));
        $item  = $quote->quoteItems()->create([
            'company_id' => $this->company->id,
            'item_name'  => 'Design',
            'quantity'   => 1,
            'price'      => 100,
            'discount'   => 0,
            'subtotal'   => 100,
        ] + $this->productKeys());

        /* Act */
        $component = Livewire::actingAs($this->user)
            ->test(EditQuote::class, ['record' => $quote->id])
            ->set("data.quoteItems.record-{$item->id}.quantity", 4)
            ->set("data.quoteItems.record-{$item->id}.discount", 30)
            ->call('save');

        /* Assert */
        $component->assertHasNoFormErrors();
        $item->refresh();
        $this->assertSame(4.0, (float) $item->quantity);
        $this->assertSame('370.0000', $item->subtotal);
    }
    # endregion

    /** @return array<string, mixed> */
    private function quotePayload(array $overrides = []): array
    {
        return array_replace([
            'quote_number'     => 'Q-0730',
            'prospect_id'      => Relation::factory()->for($this->company)->prospect()->create()->id,
            'numbering_id'     => Numbering::factory()->for($this->company)->state(['type' => NumberingType::QUOTE->value])->create()->id,
            'quote_status'     => QuoteStatus::DRAFT->value,
            'quoted_at'        => '2025-05-10',
            'quote_expires_at' => '2025-06-09',
            'quoteItems'       => [],
        ], $overrides);
    }

    /** @return array{product_id: int, product_unit_id: int} */
    private function productKeys(): array
    {
        $unit    = ProductUnit::factory()->for($this->company)->create();
        $product = Product::factory()->for($this->company)->create([
            'category_id'   => ProductCategory::factory()->for($this->company)->create()->id,
            'unit_id'       => $unit->id,
            'tax_rate_id'   => TaxRate::factory()->for($this->company)->create()->id,
            'tax_rate_2_id' => null,
        ]);

        return ['product_id' => $product->id, 'product_unit_id' => $unit->id];
    }
}
