<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\SmsPromo;
use App\Models\SmsTemplate;
use App\Models\User;
use App\Services\SmsPromos;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class SmsPromosTest extends TestCase
{
    use RefreshDatabase;

    private User $anna;

    private User $mika;

    private Product $clearSight;

    protected function setUp(): void
    {
        parent::setUp();

        $this->anna = $this->cra('Anna');
        $this->mika = $this->cra('Mika');
        $this->clearSight = Product::create(['name' => 'Clear Sight 3.0', 'keywords' => 'Clearsight', 'consumption_days' => 15]);
    }

    private function cra(string $name): User
    {
        return User::create([
            'email' => strtolower($name).'@example.com', 'display_name' => $name,
            'role_id' => Role::firstWhere('slug', Role::CRA)->id, 'is_active' => true,
        ]);
    }

    private function promo(User $cra, string $name, int $price, bool $inEffect = true, ?Product $product = null): SmsPromo
    {
        return SmsPromo::create(['user_id' => $cra->id, 'product_id' => ($product ?? $this->clearSight)->id, 'name' => $name, 'price' => $price, 'quantity' => 3, 'is_active' => $inEffect]);
    }

    public function test_a_first_text_keeps_only_her_own_ticked_promos_for_its_product(): void
    {
        $mine = $this->promo($this->anna, '2 bottles + 1 free', 899);
        $theirs = $this->promo($this->mika, 'Mika promo', 799);

        $this->actingAs($this->anna)->post(route('sms-reminders.templates.store'), [
            'name' => 'First-time Clear Sight', 'purpose' => SmsTemplate::FIRST_TIME, 'product_id' => $this->clearSight->id,
            'body' => 'Hi {first_name}! Promo po: {promos}', 'is_active' => '1', 'promo_ids' => [$mine->id, $theirs->id],
        ])->assertRedirect();

        $template = SmsTemplate::sole();
        $this->assertSame([SmsTemplate::FIRST_TIME, [$mine->id]], [$template->purpose, $template->promo_ids]);
        $this->get(route('sms-reminders.templates.index'))->assertOk()->assertSee('First text for first-time buyers')->assertSee('2 bottles + 1 free');
    }

    public function test_a_cra_adds_a_promo_to_her_own_list_even_when_another_cra_is_named(): void
    {
        $this->actingAs($this->anna)->post(route('sms-reminders.templates.promos.store', ['cra' => $this->mika->id]), [
            'product_id' => $this->clearSight->id, 'name' => '2 bottles + 1 free', 'price' => 899, 'quantity' => 3, 'is_active' => 1,
        ])->assertRedirect(route('sms-reminders.templates.index').'#promos')->assertSessionHasNoErrors();

        $promo = SmsPromo::sole();
        $this->assertSame([$this->anna->id, '2 bottles + 1 free', 899, 3, true], [$promo->user_id, $promo->name, $promo->price, $promo->quantity, $promo->is_active]);

        $this->get(route('sms-reminders.templates.index'))->assertOk()->assertSee('2 bottles + 1 free')->assertSee('₱899');
    }

    public function test_a_promo_needs_a_name_price_and_bottles_and_never_goes_on_a_tsd_add_on(): void
    {
        $this->actingAs($this->anna)->post(route('sms-reminders.templates.promos.store'), [])
            ->assertSessionHasErrors(['product_id', 'name', 'price', 'quantity']);

        $tsd = Product::create(['name' => 'Haplunas', 'is_tsd' => true, 'keywords' => 'Haplunas']);
        $this->post(route('sms-reminders.templates.promos.store'), ['product_id' => $tsd->id, 'name' => 'Promo', 'price' => 100, 'quantity' => 1])
            ->assertSessionHasErrors('product_id');

        $this->assertSame(0, SmsPromo::count());
    }

    public function test_a_cra_cannot_change_another_cras_promo(): void
    {
        $mikas = $this->promo($this->mika, 'Mikas promo', 500);
        $edit = ['product_id' => $this->clearSight->id, 'name' => 'Changed', 'price' => 1, 'quantity' => 1];

        $this->actingAs($this->anna)->put(route('sms-reminders.templates.promos.update', $mikas), $edit)->assertForbidden();
        $this->patch(route('sms-reminders.templates.promos.toggle', $mikas))->assertForbidden();
        $this->delete(route('sms-reminders.templates.promos.destroy', $mikas))->assertForbidden();
        $this->get(route('sms-reminders.templates.index'))->assertDontSee('Mikas promo');

        $this->assertSame(['Mikas promo', true], [$mikas->fresh()->name, $mikas->fresh()->is_active]);
    }

    public function test_a_cra_turns_her_promo_off_and_on_edits_and_deletes_it(): void
    {
        $promo = $this->promo($this->anna, '2 bottles + 1 free', 899);

        $this->actingAs($this->anna)->patch(route('sms-reminders.templates.promos.toggle', $promo))->assertRedirect();
        $this->assertFalse($promo->fresh()->is_active);
        $this->patch(route('sms-reminders.templates.promos.toggle', $promo));
        $this->assertTrue($promo->fresh()->is_active);

        $this->put(route('sms-reminders.templates.promos.update', $promo), ['product_id' => $this->clearSight->id, 'name' => '3 bottles + 2 free', 'price' => 1399, 'quantity' => 5])
            ->assertSessionHasNoErrors();
        $this->assertSame(['3 bottles + 2 free', 1399, 5, false], [$promo->fresh()->name, $promo->fresh()->price, $promo->fresh()->quantity, $promo->fresh()->is_active]);

        $this->delete(route('sms-reminders.templates.promos.destroy', $promo))->assertRedirect();
        $this->assertModelMissing($promo);
    }

    public function test_the_promo_message_needs_promos_and_the_default_text_saves_as_the_default(): void
    {
        $this->actingAs($this->anna)->put(route('sms-reminders.templates.promo-message'), ['promo_body' => 'Hi {first_name}, may promo po kami!'])
            ->assertSessionHasErrors(['promo_body' => 'The promo message needs {promos}, where the promos in effect go.']);
        $this->assertNull($this->anna->fresh()->sms_promo_body);

        $this->put(route('sms-reminders.templates.promo-message'), ['promo_body' => 'Promo po: {promos}'])->assertSessionHasNoErrors();
        $this->assertSame('Promo po: {promos}', $this->anna->fresh()->sms_promo_body);
        $this->assertNull($this->mika->fresh()->sms_promo_body);

        $this->put(route('sms-reminders.templates.promo-message'), ['promo_body' => config('sms_reminders.promo_body')]);
        $this->assertNull($this->anna->fresh()->sms_promo_body);
    }

    public function test_the_message_lists_only_her_promos_in_effect_for_the_product_cheapest_first(): void
    {
        $this->anna->update(['sms_name' => 'Ate Jo']);
        $this->anna->forceFill(['sms_promo_body' => 'Hi {first_name}! {product}:'."\n".'{promos}'."\n".'- {cra_name}'])->save();
        $other = Product::create(['name' => 'Sleep Well', 'keywords' => 'Sleep', 'consumption_days' => 30]);
        $this->promo($this->anna, '3 bottles + 2 free', 1399);
        $this->promo($this->anna, '2 bottles + 1 free', 899);
        $this->promo($this->anna, 'Old promo', 500, inEffect: false);
        $this->promo($this->anna, 'Other product', 300, product: $other);
        $this->promo($this->mika, 'Mikas promo', 100);

        $message = app(SmsPromos::class)->message($this->anna->fresh(), $this->clearSight->id, 'Clear Sight 3.0', 'Maria');

        $this->assertSame("Hi Maria! Clear Sight 3.0:\n1) 2 bottles + 1 free - P899\n2) 3 bottles + 2 free - P1,399\n- Ate Jo", $message);
        $this->assertNull(app(SmsPromos::class)->message($this->mika, $other->id, 'Sleep Well', 'Maria'));
    }

    public function test_a_promo_name_is_escaped_on_the_page(): void
    {
        $this->promo($this->anna, '<script>alert(1)</script>', 899);

        $this->actingAs($this->anna)->get(route('sms-reminders.templates.index'))->assertOk()
            ->assertSee('&lt;script&gt;alert(1)&lt;/script&gt;', false)
            ->assertDontSee('<script>alert(1)</script>', false);
    }
}
