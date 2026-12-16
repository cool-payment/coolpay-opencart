<?php

/**
 * CoolPay for OpenCart.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\OpenCart\Adapter;

use CoolPay\OpenCart\OrderData;
use CoolPay\Util\Money;

/**
 * Reads what the checkout session needs from an OpenCart order (getOrder(), getProducts(), getTotals() of the
 * checkout/order model). OpenCart stores amounts in the default currency; the order currency must be IDR.
 */
final class OrderMapper
{
    private function __construct()
    {
    }

    /**
     * @param array<string, mixed>       $order    model checkout/order getOrder()
     * @param list<array<string, mixed>> $products model checkout/order getProducts()
     * @param list<array<string, mixed>> $totals   model checkout/order getTotals()
     *
     * @throws \InvalidArgumentException when the order is not in IDR
     */
    public static function toOrderData(array $order, array $products, array $totals): OrderData
    {
        $total = self::total($order);
        $rate = (float) ($order['currency_value'] ?? 1);

        $shipping = 0.0;
        foreach ($totals as $line) {
            if (($line['code'] ?? '') === 'shipping') {
                $shipping += (float) $line['value'] * $rate;
            }
        }

        $lines = [];
        foreach ($products as $product) {
            $lines[] = [
                'name' => html_entity_decode((string) $product['name'], ENT_QUOTES, 'UTF-8'),
                'qty' => (int) $product['quantity'],
                // Unit price with tax in IDR; a fraction makes CheckoutItems send one line instead.
                'price' => self::number(((float) $product['price'] + (float) ($product['tax'] ?? 0)) * $rate),
            ];
        }
        // Vouchers, coupons, taxes on shipping, and other order totals make the lines not add up: CheckoutItems then
        // sends one line "Pesanan #<order id>".

        $name = trim(html_entity_decode((string) ($order['firstname'] ?? '') . ' ' . (string) ($order['lastname'] ?? ''), ENT_QUOTES, 'UTF-8'), " \t\n\r\0\x0B");

        return new OrderData(
            (int) $order['order_id'],
            (string) $order['order_id'],
            $total,
            self::wholeRupiah($shipping),
            $lines,
            $name,
            (string) ($order['email'] ?? ''),
            (string) ($order['telephone'] ?? ''),
            (string) ($order['currency_code'] ?? '')
        );
    }

    /**
     * Order total in whole rupiah (a fraction of a rupiah, which an IDR store with 0 decimals never has, is rounded
     * half up by Money::toRupiah()).
     *
     * @param array<string, mixed> $order
     *
     * @throws \InvalidArgumentException when the order currency is not IDR
     */
    public static function total(array $order): int
    {
        if (strtoupper((string) ($order['currency_code'] ?? '')) !== 'IDR') {
            throw new \InvalidArgumentException('CoolPay accepts orders in IDR only.');
        }

        return Money::toRupiah(round((float) $order['total'] * (float) ($order['currency_value'] ?? 1), 2));
    }

    /**
     * A shipping amount in whole rupiah; 0 when it is not a whole number (the order then goes in one line with the
     * shipping inside it, so the session amount stays exact).
     */
    private static function wholeRupiah(float $value): int
    {
        $rounded = round($value, 2);

        return $rounded >= 0 && floor($rounded) === $rounded ? (int) $rounded : 0;
    }

    /**
     * A whole number as int, anything else as a string CheckoutItems will refuse (so the order is summarised in
     * one line instead of sending a rounded price).
     *
     * @return int|string
     */
    private static function number(float $value)
    {
        $rounded = round($value, 2);
        if (floor($rounded) === $rounded) {
            return (int) $rounded;
        }

        return number_format($rounded, 2, '.', '');
    }
}
