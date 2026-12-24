<?php

declare(strict_types=1);

namespace Ivanange\Billing\Database\Factories;

use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Ivanange\Billing\Billing;

/**
 * Builds the app's own class when billing.models replaces one. Values are
 * fixed, so the app does not need Faker.
 *
 * @template TModel of Model
 *
 * @extends Factory<TModel>
 */
abstract class BillingFactory extends Factory
{
    /** A key of billing.models. */
    protected const string MODEL = '';

    /** @return class-string<TModel> */
    public function modelName(): string
    {
        /** @var class-string<TModel> */
        return Billing::model(static::MODEL);
    }

    /** Older Laravel versions fail here when Faker is not installed. */
    protected function withFaker(): null
    {
        return null;
    }
}
