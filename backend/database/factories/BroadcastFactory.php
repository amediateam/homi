<?php

namespace Database\Factories;

use App\Models\Broadcast;
use App\Services\Delivery\BroadcastService;
use Illuminate\Database\Eloquent\Factories\Factory;

/** @extends Factory<Broadcast> */
class BroadcastFactory extends Factory
{
    /** @return array{audience: string, texts: array{ru: string, uz: string, en: string}, created_by: string} */
    public function definition(): array
    {
        return [
            'audience' => BroadcastService::SERVICE_NEWS,
            'texts' => ['ru' => 'Новости сервиса', 'uz' => 'Xizmat yangiliklari', 'en' => 'Service news'],
            'created_by' => 'operator',
        ];
    }
}
