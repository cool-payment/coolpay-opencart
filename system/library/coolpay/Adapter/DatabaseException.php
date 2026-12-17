<?php

/**
 * CoolPay for OpenCart.
 *
 * @author    PT Hobicode Teknologi Indonesia
 * @copyright 2026 PT Hobicode Teknologi Indonesia
 * @license   MIT
 */

namespace CoolPay\OpenCart\Adapter;

/**
 * A database fault (a failed query or write). Transient by nature: a callback that meets one is answered 5xx, so
 * CoolPay sends it again.
 */
final class DatabaseException extends \RuntimeException
{
}
