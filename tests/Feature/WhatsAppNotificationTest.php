<?php

namespace Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class WhatsAppNotificationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        Http::preventStrayRequests();
    }

    public function test_disabled_setting_skips_whatsapp_request(): void
    {
        config(['services.wa_gateway.enabled' => false]);
        Http::fake();

        $response = $this->invokeWhatsAppHelper();

        $this->assertNull($response);
        Http::assertNothingSent();
    }

    public function test_enabled_setting_sends_whatsapp_request(): void
    {
        config([
            'services.wa_gateway.enabled' => true,
            'services.wa_gateway.username' => 'user-uji',
            'services.wa_gateway.password' => 'sandi-uji',
            'services.wa_gateway.device_id' => 'device-uji',
            'services.wa_gateway.url' => 'https://wa.example.test/send',
        ]);
        Http::fake(['wa.example.test/*' => Http::response(['success' => true])]);

        $this->invokeWhatsAppHelper();

        Http::assertSent(function ($request) {
            return $request->url() === 'https://wa.example.test/send'
                && $request->method() === 'POST'
                && $request->data() === [
                    'phone' => '6281234567890',
                    'message' => 'Pesan uji',
                ]
                && $request->hasHeader('X-Device-Id', 'device-uji')
                && $request->hasHeader('Authorization');
        });
    }

    public function test_environment_value_false_is_parsed_as_boolean_false(): void
    {
        $this->assertFalse(filter_var('false', FILTER_VALIDATE_BOOLEAN));
        $this->assertTrue(filter_var('true', FILTER_VALIDATE_BOOLEAN));
    }

    private function invokeWhatsAppHelper(): mixed
    {
        $controller = app(\App\Http\Controllers\FormulirController::class);
        $method = new \ReflectionMethod($controller, 'kirimWhatsApp');
        $method->setAccessible(true);

        return $method->invoke($controller, '6281234567890', 'Pesan uji');
    }
}
