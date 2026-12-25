<?php

namespace Tests\Feature;

use App\Models\Lab;
use Database\Seeders\CatalogSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class ArticleIntegrityTest extends TestCase
{
    use RefreshDatabase;

    /** Work of PortSwigger that must not be presented as ours. */
    private const FALSE_CLAIM = '/SecDevLab(\'s|’s)?( Ltd| extensive)? (founder|research|Certified)|\(SecDevLab\)|(tim |Riset )SecDevLab|PortSwigger\\\\\'s|SecDevLab, (the makers|pengembang|Dafydd)|SecDevLab (has developed|in our)|(pendiri|riset|dari|oleh) SecDevLab\b|\bour (Director of Research|research (team|page)|20\d\d research)|(tim riset|Direktur Riset|makalah riset|halaman riset) kami/iu';

    /**
     * @return array<string, array{string}>
     */
    public static function locales(): array
    {
        return ['English' => ['en'], 'Indonesian' => ['id']];
    }

    #[DataProvider('locales')]
    public function test_articles_credit_portswigger_and_show_every_image(string $locale): void
    {
        $this->seed(CatalogSeeder::class);
        $this->fakeCveApis();
        $this->withSession(['locale' => $locale]);

        $claims = $missing = $interviews = [];
        foreach ([...array_keys(config('academy_routes')), ...Lab::pluck('href')] as $url) {
            $html = (string) $this->get($url)->getContent();
            $text = preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($html)));
            if (preg_match(self::FALSE_CLAIM, $text, $m, PREG_OFFSET_CAPTURE)) {
                $claims[$url] = substr($text, max(0, $m[0][1] - 60), 160);
            }
            if (preg_match('/rauschecker|villarreal|vavra/i', $html)) {
                $interviews[] = $url;
            }
            preg_match_all('/<img[^>]+src="(\/[^"?]+)/', $html, $images);
            foreach ($images[1] as $src) {
                if (! is_file(public_path(rawurldecode($src)))) {
                    $missing[$src] = $url;
                }
            }
        }

        $this->assertSame([], $claims);
        $this->assertSame([], $missing);
        $this->assertSame([], $interviews);
    }

    #[DataProvider('locales')]
    public function test_the_credits_page_says_who_made_the_material(string $locale): void
    {
        $statement = ['en' => 'It is not affiliated with or endorsed by PortSwigger', 'id' => 'tidak berafiliasi dengan dan tidak didukung oleh PortSwigger'];

        $this->withSession(['locale' => $locale])->get('/web-security/credits')->assertOk()->assertSee($statement[$locale]);
    }

    public function test_the_learner_interviews_are_gone(): void
    {
        foreach (['andres-rauschecker', 'johnny-villarreal', 'kamil-vavra'] as $name) {
            $this->get("/web-security/getting-started/{$name}")->assertNotFound();
            $this->get("/web-security/getting-started/{$name}/index.html")->assertNotFound();
        }

        $this->get('/web-security/getting-started')->assertOk();
    }
}
