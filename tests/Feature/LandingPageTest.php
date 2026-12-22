<?php

namespace Tests\Feature;

use Tests\TestCase;

class LandingPageTest extends TestCase
{
    public function test_landing_defaults_to_english_and_mirrors_the_browser_language(): void
    {
        $this->get('/')->assertOk()
            ->assertSee('<html lang="en" dir="ltr">', false)
            ->assertSee('Your car talks.');

        $this->get('/', ['Accept-Language' => 'ar-EG,ar;q=0.9,en;q=0.5'])->assertOk()
            ->assertSee('<html lang="ar" dir="rtl">', false)
            ->assertSee('عربيتك بتتكلم.');
    }

    public function test_language_link_overrides_the_browser_language(): void
    {
        $this->get('/?lang=en', ['Accept-Language' => 'ar'])->assertOk()->assertSee('lang="en" dir="ltr"', false);
        $this->get('/?lang=ar')->assertOk()->assertSee('lang="ar" dir="rtl"', false)->assertSee(route('privacy', ['lang' => 'ar']));
        $this->get('/?lang=fr')->assertOk()->assertSee('lang="en" dir="ltr"', false);
    }

    public function test_every_landing_text_is_translated_and_every_scene_image_exists(): void
    {
        $this->assertSame(array_keys(__('landing', [], 'en')), array_keys(__('landing', [], 'ar')));

        foreach (['en', 'ar'] as $locale) {
            $this->get('/?lang='.$locale)->assertOk()->assertDontSee('landing.');
            foreach (['home', 'diagnosis', 'report'] as $screen) {
                $this->assertFileExists(public_path("images/landing/{$screen}-{$locale}.jpg"));
            }
        }
    }
}
