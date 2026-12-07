<?php

namespace Tests\Unit;

use App\Services\Conversions\ConversionReport;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ConversionReportMessageTest extends TestCase
{
    private function data(array $over = []): array
    {
        return $over + [
            'date' => Carbon::parse('2026-12-05', 'Europe/Kyiv'), 'mode' => 'live',
            'total' => 12, 'qualified' => 10, 'sale' => 2, 'accepted' => 12, 'in_progress' => 0, 'resend' => 0, 'failed' => 0,
            'with_gclid' => 9, 'without_gclid' => 3, 'gclid_found' => 2, 'cancelled' => 1, 'pending' => 4,
            'waiting_gclid' => 1, 'failed_open' => 0, 'failed_examples' => [], 'stuck' => 0, 'unaccepted_ids' => [17336, 17337], 'accepted_new' => 10, 'new_days' => 10, 'accepted_by_manager' => ['Рабченюк' => 6, 'Смірнова' => 4],
            'accepted_new_leads' => [['id' => 17223, 'date' => '30.11'], ['id' => 17226, 'date' => '01.12'], ['id' => 17250, 'date' => '01.12']],
        ];
    }

    public function test_ok_report(): void
    {
        $text = (new ConversionReport)->message($this->data());

        $this->assertStringContainsString('✅ Технічних проблем немає', $text);
        $this->assertStringContainsString('Увага! 12 заявок не оброблено', $text);
        $this->assertStringContainsString('Через це не відправлено в Google!', $text);
        $this->assertStringContainsString('Заявки в статусі «Новий», 12 шт.:', $text);
        $this->assertStringContainsString('Менеджери повинні змінити статуси в кожній заявці.', $text);
        // Необроблені заявки йдуть вище за техніку.
        $this->assertLessThan(mb_strpos($text, 'Відправка в Google'), mb_strpos($text, 'не оброблено'));
        $this->assertStringContainsString('Відправлено: <b>12</b> (кваліфікація 10, продаж 2)', $text);
        $this->assertStringContainsString('З gclid: <b>9</b> (75%)', $text);
        $this->assertStringContainsString("Ніхто не взяв у роботу: <b>2</b>\n#17336, #17337", $text);
        $this->assertStringContainsString("Взяті, але статус не змінений: <b>10</b>\nРабченюк 6, Смірнова 4", $text);
    }

    public function test_problem_report(): void
    {
        $text = (new ConversionReport)->message($this->data([
            'failed' => 1, 'failed_open' => 1,
            'failed_examples' => [['lead_id' => 7, 'kind' => 'sale', 'error' => 'bad <gclid>']],
        ]));

        $this->assertStringContainsString('🛑 <b>Технічна проблема:</b>', $text);
        $this->assertStringContainsString('заявка #7', $text);
        $this->assertStringNotContainsString('<gclid>', $text);
    }

    public function test_keyboard_links_to_leads(): void
    {
        $rows = (new ConversionReport)->keyboard($this->data());

        $this->assertCount(2, $rows);
        $this->assertSame('30.11 · #17223', $rows[0][0]['text']);
        $this->assertStringEndsWith('/enquiry/17223', $rows[0][0]['url']);
    }

    public function test_empty_day(): void
    {
        $text = (new ConversionReport)->message($this->data(['total' => 0, 'qualified' => 0, 'sale' => 0, 'accepted' => 0, 'with_gclid' => 0, 'without_gclid' => 0]));

        $this->assertStringContainsString('Цього дня конверсій не було', $text);
    }
}
