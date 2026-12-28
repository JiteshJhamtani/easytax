<?php

use Illuminate\Foundation\Testing\DatabaseTransactions;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use Tests\TestCase;

/*
|--------------------------------------------------------------------------
| Test Case
|--------------------------------------------------------------------------
|
| The closure you provide to your test functions is always bound to a specific PHPUnit test
| case class. By default, that class is "PHPUnit\Framework\TestCase". Of course, you may
| need to change it using the "pest()" function to bind a different classes or traits.
|
*/

pest()->extend(TestCase::class)
    ->use(DatabaseTransactions::class)
    ->in('Feature');

/*
|--------------------------------------------------------------------------
| Expectations
|--------------------------------------------------------------------------
|
| When you're writing tests, you often need to check that values meet certain conditions. The
| "expect()" function gives you access to a set of "expectations" methods that you can use
| to assert different things. Of course, you may extend the Expectation API at any time.
|
*/

expect()->extend('toBeOne', function () {
    return $this->toBe(1);
});

/*
|--------------------------------------------------------------------------
| Functions
|--------------------------------------------------------------------------
|
| While Pest is very powerful out-of-the-box, you may have some testing code specific to your
| project that you don't want to repeat in every file. Here you can also expose helpers as
| global functions to help you to reduce the number of lines of code in your test files.
|
*/

function something()
{
    // ..
}

function rateCardApplication(): array
{
    return [
        'rate_version' => '1', 'rate_key' => 'application', 'price' => 1, 'commission' => 999,
        'applicant_name' => 'Example exporter', 'contact_person' => 'Example', 'contact_phone' => '+91 9900000000',
        'request' => 'application', 'existing' => 'no', 'entity' => 'Company', 'pan_number' => 'ABCDE1234F',
        'address' => 'Jaipur', 'signatory' => 'Example', 'bank' => 'Example bank', 'ifsc_code' => 'ABCD0123456',
        'account_number' => '0012345678', 'account_holder' => 'Example exporter', 'branch_count' => 0, 'draft_id' => (string) Str::uuid(),
        'documents' => [
            'constitution' => [UploadedFile::fake()->create('constitution.pdf', 50)],
            'address_proof' => [UploadedFile::fake()->create('proof.pdf', 50)],
            'bank_proof' => [UploadedFile::fake()->create('bank.pdf', 50)],
        ],
    ];
}
