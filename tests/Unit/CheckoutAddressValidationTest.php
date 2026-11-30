<?php

use App\Http\Requests\Storefront\CheckoutPaymentRequest;
use Illuminate\Support\Facades\Validator;
use Tests\TestCase;

uses(TestCase::class);

it('validates the checkout address length', function (int $length, bool $shouldPass) {
    $request = new CheckoutPaymentRequest();

    $validator = Validator::make([
        'receiver_name' => 'Pembeli Uji',
        'receiver_address' => str_repeat('A', $length),
        'receiver_phone' => '081234567890',
        'stripeToken' => 'token-uji',
    ], $request->rules());

    expect($validator->passes())->toBe($shouldPass);
    expect($validator->errors()->has('receiver_address'))->toBe(! $shouldPass);
})->with([
    '255 karakter diterima' => [255, true],
    '256 karakter diterima' => [256, true],
    '500 karakter diterima' => [500, true],
    '501 karakter ditolak'  => [501, false],
]);