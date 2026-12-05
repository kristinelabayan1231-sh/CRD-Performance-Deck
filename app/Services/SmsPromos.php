<?php

namespace App\Services;

use App\Models\SmsPromo;
use App\Models\User;
use Illuminate\Support\Collection;

/**
 * A CRA's promo message (SMS Templates → Promo message): her own text, else sms_reminders.promo_body, with {promos}
 * the numbered list of her promos in effect for the customer's product, so the customer can reply 1, 2… The AI
 * follow-up agent sends it when a customer says yes to a follow-up; with no promo in effect there is no message.
 */
class SmsPromos
{
    /**
     * The CRA's promos in effect for a product, in the order the message numbers them.
     *
     * @return Collection<int, SmsPromo>
     */
    public function inEffect(User $cra, int $productId): Collection
    {
        return SmsPromo::inEffect()->where('user_id', $cra->id)->where('product_id', $productId)->orderBy('price')->orderBy('id')->get();
    }

    /**
     * The message for one customer, or null when the CRA has no promo in effect for the product.
     */
    public function message(User $cra, int $productId, string $productName, string $firstName): ?string
    {
        $promos = $this->inEffect($cra, $productId);

        return $promos->isEmpty() ? null : self::fill(self::bodyFor($cra), $firstName, $productName, $cra->smsName(), $promos);
    }

    public static function bodyFor(User $cra): string
    {
        return $cra->sms_promo_body ?: (string) config('sms_reminders.promo_body');
    }

    /**
     * @param  Collection<int, SmsPromo>  $promos
     */
    public static function fill(string $body, string $firstName, string $productName, string $craName, Collection $promos): string
    {
        return trim(strtr($body, [
            '{first_name}' => $firstName,
            '{product}' => $productName,
            '{cra_name}' => $craName,
            '{promos}' => self::lines($promos),
        ]));
    }

    /**
     * "1) 2 bottles + 1 free - P899", one line per promo.
     *
     * @param  Collection<int, SmsPromo>  $promos
     */
    public static function lines(Collection $promos): string
    {
        return $promos->values()->map(fn (SmsPromo $promo, int $index) => ($index + 1).') '.$promo->name.' - '.$promo->priceForText())->join("\n");
    }
}
