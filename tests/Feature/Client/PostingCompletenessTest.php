<?php

namespace Tests\Feature\Client;

use Illuminate\Support\Facades\Process;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * The "Live preview of matching" meter on Post a project.
 *
 * The meter is computed in the browser by projectFormCompletion() in
 * resources/js/types/client.ts, so these run that exact function under Node
 * (which strips the TypeScript types itself) rather than a PHP copy of it.
 *
 * "Describe the users of the system" used to be `description.length >= 160`,
 * a length check: a short brief naming its cashiers stayed unlit and held the
 * meter at 67%, while a long one naming nobody passed.
 */
class PostingCompletenessTest extends TestCase
{
    /**
     * @return array<string, array{0: array{title: string, description: string, objectives: string}, 1: int, 2: bool}>
     */
    public static function briefs(): array
    {
        $noUsers = 'A system to track stock in and out, with reorder alerts and monthly sales reports so that purchasing can be planned properly every month of the year without guesswork.';

        return [
            'an empty form' => [['title' => '', 'description' => '', 'objectives' => ''], 0, false],
            'a title alone' => [['title' => 'Inventory', 'description' => '', 'objectives' => ''], 0, false],
            'title and description, nobody named' => [['title' => 'Inventory', 'description' => 'Track stock in and out.', 'objectives' => ''], 33, false],
            'everything but the users' => [['title' => 'Inventory', 'description' => 'Track stock in and out.', 'objectives' => 'Alert before stock runs out'], 67, false],
            'a long description still has to name someone' => [['title' => 'Inventory', 'description' => $noUsers, 'objectives' => 'Alert before stock runs out'], 67, false],
            'a short brief that names its cashiers' => [['title' => 'POS', 'description' => 'Our cashiers ring up sales.', 'objectives' => 'Print receipts'], 100, true],
            'staff in capitals' => [['title' => 'Logbook', 'description' => 'STAFF log each delivery.', 'objectives' => 'Daily summary'], 100, true],
            'used by' => [['title' => 'Kiosk', 'description' => 'Used by the front desk all day.', 'objectives' => 'Faster check-in'], 100, true],
            'utilized by' => [['title' => 'Kiosk', 'description' => 'Utilized by walk-ins.', 'objectives' => 'Faster check-in'], 100, true],
            'who will use' => [['title' => 'Portal', 'description' => 'Who will use it: our encoders.', 'objectives' => 'Fewer errors'], 100, true],
            'for our' => [['title' => 'Inventory', 'description' => 'An inventory for our three shops.', 'objectives' => 'One stock count'], 100, true],
            'a plural role' => [['title' => 'Clinic', 'description' => 'Patients book; nurses confirm.', 'objectives' => 'No double booking'], 100, true],
            'a branch' => [['title' => 'Stock', 'description' => 'Each branch sends its count.', 'objectives' => 'Weekly report'], 100, true],
            'user-friendly is not a user' => [['title' => 'Site', 'description' => 'A user-friendly website.', 'objectives' => 'Look modern'], 67, false],
            'client-side is not a client' => [['title' => 'Site', 'description' => 'Client-side rendering only.', 'objectives' => 'Load fast'], 67, false],
            'a role inside another word is not a role' => [['title' => 'Tool', 'description' => 'Superusers and staffing levels.', 'objectives' => 'Plan shifts'], 67, false],
            'users without objectives' => [['title' => 'POS', 'description' => 'Our cashiers ring up sales.', 'objectives' => '   '], 67, true],
        ];
    }

    /**
     * @param  array{title: string, description: string, objectives: string}  $brief
     */
    #[DataProvider('briefs')]
    public function test_the_meter_reads_the_brief(array $brief, int $percentage, bool $describesUsers): void
    {
        $result = $this->completion($brief);

        $this->assertSame($percentage, $result['percentage']);
        $this->assertSame(
            ['Title and description written', 'Describe the users of the system', 'List the objectives'],
            array_column($result['checklist'], 'label'),
        );
        $this->assertSame($describesUsers, $result['checklist'][1]['done']);
    }

    public function test_the_meter_climbs_one_step_at_a_time_to_full(): void
    {
        $steps = [
            ['title' => '', 'description' => '', 'objectives' => ''],
            ['title' => 'POS', 'description' => 'Ring up sales.', 'objectives' => ''],
            ['title' => 'POS', 'description' => 'Ring up sales.', 'objectives' => 'Print receipts'],
            ['title' => 'POS', 'description' => 'Our cashiers ring up sales.', 'objectives' => 'Print receipts'],
        ];

        $this->assertSame([0, 33, 67, 100], array_map(
            fn (array $brief): int => $this->completion($brief)['percentage'],
            $steps,
        ));
    }

    /**
     * Run projectFormCompletion() on a brief.
     *
     * @param  array{title: string, description: string, objectives: string}  $brief
     * @return array{percentage: int, checklist: list<array{label: string, done: bool}>}
     */
    private function completion(array $brief): array
    {
        if (! Process::run(['node', '--version'])->successful()) {
            $this->markTestSkipped('Node is not installed, so the TypeScript meter cannot be run.');
        }

        $script = <<<'JS'
            import { pathToFileURL } from 'node:url';
            let input = '';
            for await (const chunk of process.stdin) input += chunk;
            const { projectFormCompletion } = await import(pathToFileURL(process.argv[1]).href);
            process.stdout.write(JSON.stringify(projectFormCompletion({ ...JSON.parse(input), skills: [] })));
            JS;

        $result = Process::input(json_encode($brief))->run([
            'node', '--input-type=module', '--disable-warning=ExperimentalWarning', '-e', $script,
            resource_path('js/types/client.ts'),
        ]);

        $this->assertTrue($result->successful(), $result->errorOutput());

        return json_decode($result->output(), true);
    }
}
