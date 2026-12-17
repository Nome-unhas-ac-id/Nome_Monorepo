<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * A basic test example.
     */
    public function test_the_application_returns_a_successful_response(): void
    {
        $response = $this->get('/');

        $response->assertStatus(200);
    }

    public function test_logo_image_can_be_served(): void
    {
        $response = $this->get('/images/nome-logo.png');

        $response->assertStatus(200);
        $response->assertHeader('Content-Type', 'image/png');
    }

    public function test_auth_routes_return_successful_responses(): void
    {
        $this->get('/login')->assertStatus(200)->assertSee('Selamat Datang');
        $this->get('/signup')->assertStatus(200)->assertSee('Buat Akun');
        $this->get('/forgot-password')->assertStatus(200)->assertSee('Lupa Kata Sandi?');
    }

    public function test_memo_form_includes_letter_fields_and_honest_draft_actions(): void
    {
        $this->get('/add-memo')
            ->assertOk()
            ->assertSee('Nomor Surat')
            ->assertSee('Pangkat Penandatangan')
            ->assertSee('Simpan Draf di Tab Ini')
            ->assertSee('Maksimal 100 MB')
            ->assertDontSee('500 MB');
    }

    public function test_upload_forms_offer_optional_stt_and_llm_choices(): void
    {
        foreach (['/add-memo', '/preview?memo=abc'] as $page) {
            $this->get($page)
                ->assertOk()
                ->assertSee('data-testid="ai-options"', false)
                ->assertSee('Pengaturan AI (opsional)')
                ->assertSee('Transkripsi (STT)')
                ->assertSee('Pembuat notulen (LLM)')
                ->assertSee('x-data="nomeModelPicker(\'stt\')"', false)
                ->assertSee('x-data="nomeModelPicker(\'llm\')"', false)
                ->assertSee('Cari model atau provider...')
                ->assertSee('data-testid="ai-setup-notice"', false)
                ->assertSee(route('settings').'#ai', false);
        }
    }

    public function test_settings_page_lets_users_add_api_keys_and_download_local_models(): void
    {
        $this->get('/settings')
            ->assertOk()
            ->assertSee('x-data="nomeAiSettings"', false)
            ->assertSee('id="ai"', false)
            ->assertSee('data-testid="ai-setup-notice"', false)
            ->assertSee('data-testid="local-models-stt"', false)
            ->assertSee('data-testid="local-models-llm"', false)
            ->assertSee('type="password"', false);
    }

    public function test_ai_picker_script_is_served_with_the_ui(): void
    {
        $ui = file_get_contents(public_path('js/nome-ui.js'));

        $this->assertStringContainsString("from './ai-options.js'", $ui);
        $this->assertStringContainsString("api.request('ai/providers')", $ui);
        $this->assertFileExists(public_path('js/ai-options.js'));
    }

    public function test_local_draft_preview_does_not_show_sample_ai_results(): void
    {
        $this->get('/preview?draft=1')
            ->assertOk()
            ->assertViewIs('draft-preview')
            ->assertSee('Kembali Sunting Draf')
            ->assertDontSee('confidence_score')
            ->assertDontSee('Rapat Sinkronisasi Rencana Kerja');

        $this->get('/preview')->assertOk()->assertViewIs('preview');
    }

    public function test_history_filters_match_the_documented_processing_states(): void
    {
        $this->get('/history')
            ->assertOk()
            ->assertSee("selectedStatus = 'pending'", false)
            ->assertSee("selectedStatus = 'processing'", false)
            ->assertSee("selectedStatus = 'failed'", false)
            ->assertDontSee('selectedCategory');
    }

    public function test_pages_point_the_api_client_at_the_configured_backend(): void
    {
        config(['services.backend.url' => 'https://backend.example.test']);

        $this->get('/memo')
            ->assertOk()
            ->assertSee('<meta name="nome-api-base" content="https://backend.example.test/api/">', false);
    }

    public function test_without_a_backend_url_the_api_client_stays_same_origin(): void
    {
        config(['services.backend.url' => '']);

        $this->get('/login')
            ->assertOk()
            ->assertSee('<meta name="nome-api-base" content="/api/">', false);
    }

    public function test_frontend_no_longer_serves_its_own_api(): void
    {
        $this->postJson('/api/auth/login', ['email' => 'a@b.test', 'password' => 'x'])->assertNotFound();
        $this->postJson('/api/webhooks/nome-callback', [])->assertNotFound();
    }
}
