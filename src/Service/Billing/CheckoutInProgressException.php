<?php

namespace App\Service\Billing;

/**
 * A new checkout refused because another one (another tab) of the same
 * customer couldn't be expired — most likely it's being paid right now.
 * The customer is asked to wait and reload instead of getting a second
 * subscription (StripeBilling::expireOpenCheckouts()).
 */
final class CheckoutInProgressException extends \RuntimeException
{
}
