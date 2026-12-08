<?php

declare(strict_types=1);

/*
 * This file is part of the Kimai time-tracking app.
 *
 * For the full copyright and license information, please view the LICENSE
 * file that was distributed with this source code.
 */

namespace KimaiPlugin\PlannerBundle\Tests\Resources;

use App\Entity\User;
use KimaiPlugin\PlannerBundle\Entity\PlannedActivity;
use KimaiPlugin\PlannerBundle\Planner\WeeklyPlannerData;
use KimaiPlugin\PlannerBundle\Planner\WeeklyPlannerDay;
use KimaiPlugin\PlannerBundle\Planner\WeeklyPlannerUserRow;
use KimaiPlugin\PlannerBundle\Repository\Query\PlannerQuery;
use PHPUnit\Framework\TestCase;
use Symfony\Bridge\Twig\TokenParser\FormThemeTokenParser;
use Symfony\Component\String\UnicodeString;
use Twig\Environment;
use Twig\Loader\ArrayLoader;
use Twig\Loader\ChainLoader;
use Twig\Loader\FilesystemLoader;
use Twig\TwigFilter;
use Twig\TwigFunction;
use Twig\TwigTest;

/**
 * Renders the grid of the planner page, with Kimai's layout, macros and Twig functions replaced by stubs, to check
 * what the template offers on each row: the controller decides who may plan for whom, the template has to follow it.
 */
class IndexTemplateTest extends TestCase
{
    private const MONDAY = '2026-11-23';

    public function testOnlyRowsOfPlannableUsersOfferNewPlanning(): void
    {
        $xpath = $this->render(canCreate: true, creatableUsers: [1], editable: []);

        // the user you may plan for: empty days and the bottom row open the create dialog
        $this->assertGreaterThan(0, $this->countIn($xpath, 1, 'td[@data-planner-date]'));
        $this->assertGreaterThan(0, $this->countIn($xpath, 1, 'td//a[contains(@href, "planner_activity_create")]'));
        $this->assertSame(1, $this->countIn($xpath, 1, 'td//a[contains(@class, "planner-add-project")]'));

        // the user you may only look at: no create link, no drop target, no "Add project"
        $this->assertSame(0, $this->countIn($xpath, 2, 'td[@data-planner-date]'));
        $this->assertSame(0, $this->countIn($xpath, 2, 'td//a[contains(@href, "planner_activity_create")]'));
        $this->assertSame(0, $this->countIn($xpath, 2, 'td//a[contains(@class, "planner-add-project")]'));
    }

    public function testNoRowOffersNewPlanningWithoutCreatePermission(): void
    {
        // creatableUsers is empty without create_planner, but the template must not rely on that alone
        $xpath = $this->render(canCreate: false, creatableUsers: [1, 2], editable: []);

        foreach ([1, 2] as $userId) {
            $this->assertSame(0, $this->countIn($xpath, $userId, 'td[@data-planner-date]'));
            $this->assertSame(0, $this->countIn($xpath, $userId, 'td//a[contains(@href, "planner_activity_create")]'));
        }
    }

    public function testOnlyPlanningsYouMayEditOpenTheEditDialog(): void
    {
        $xpath = $this->render(canCreate: true, creatableUsers: [1], editable: [1]);

        $editable = $this->bars($xpath, 1);
        $this->assertCount(1, $editable);
        $this->assertSame('a', $editable[0]->nodeName);
        $this->assertStringContainsString('planner_activity_edit', $editable[0]->getAttribute('href'));
        $this->assertStringContainsString('modal-ajax-form', $editable[0]->getAttribute('class'));
        $this->assertTrue($editable[0]->hasAttribute('data-planner-move-url'));

        // a colleague's planning is shown, with its note in the tooltip, but opens nothing and cannot be moved
        $readOnly = $this->bars($xpath, 2);
        $this->assertCount(1, $readOnly);
        $this->assertSame('div', $readOnly[0]->nodeName);
        $this->assertFalse($readOnly[0]->hasAttribute('href'));
        $this->assertStringNotContainsString('modal-ajax-form', $readOnly[0]->getAttribute('class'));
        $this->assertStringContainsString('planner-readonly', $readOnly[0]->getAttribute('class'));
        $this->assertFalse($readOnly[0]->hasAttribute('data-planner-move-url'));
        $this->assertStringContainsString('Note of user 2', $readOnly[0]->getAttribute('data-planner-note'));
        $this->assertStringContainsString('Note of user 2', $readOnly[0]->getAttribute('aria-label'));
        $handles = $xpath->query('.//*[@data-planner-handle]', $readOnly[0]);
        $this->assertNotFalse($handles);
        $this->assertSame(0, $handles->length);
    }

    /**
     * @param array<int> $creatableUsers
     * @param array<int> $editable users whose plannings the viewer may edit
     */
    private function render(bool $canCreate, array $creatableUsers, array $editable): \DOMXPath
    {
        $monday = new \DateTimeImmutable(self::MONDAY);
        $data = new WeeklyPlannerData($monday, $monday->modify('+6 days'));
        foreach ([1, 2] as $userId) {
            $data->addRow($this->row($userId, $monday));
        }

        $html = $this->twig($editable)->render('@Planner/index.html.twig', [
            'plannerData' => $data,
            'query' => new PlannerQuery(),
            'toolbarForm' => null,
            'selectedDate' => $monday,
            'currentWeek' => $monday,
            'prevWeek' => $monday->modify('-1 week')->format('Y-m-d'),
            'nextWeek' => $monday->modify('+1 week')->format('Y-m-d'),
            'prevPeriod' => $monday->modify('-1 week')->format('Y-m-d'),
            'nextPeriod' => $monday->modify('+1 week')->format('Y-m-d'),
            'todayWeek' => $monday->format('Y-m-d'),
            'weeks' => 1,
            'weekOptions' => [1, 2, 4],
            'canCreate' => $canCreate,
            'creatableUsers' => $creatableUsers,
        ]);

        $document = new \DOMDocument();
        $this->assertTrue(@$document->loadHTML('<?xml encoding="utf-8"?><table>' . $html . '</table>'));

        return new \DOMXPath($document);
    }

    /**
     * A user with a contract of eight hours on weekdays and one planning on Tuesday and Wednesday.
     */
    private function row(int $userId, \DateTimeImmutable $monday): WeeklyPlannerUserRow
    {
        $user = new User();
        (new \ReflectionProperty(User::class, 'id'))->setValue($user, $userId);
        $user->setUserIdentifier('user' . $userId);

        $activity = new PlannedActivity();
        (new \ReflectionProperty(PlannedActivity::class, 'id'))->setValue($activity, $userId * 10);
        $activity->setUser($user);
        $activity->setTitle('Planning of user ' . $userId);
        $activity->setComment('Note of user ' . $userId);
        $activity->setBegin(\DateTime::createFromImmutable($monday->modify('+1 day')));
        $activity->setEnd(\DateTime::createFromImmutable($monday->modify('+2 days')));
        $activity->setHoursPerDay(4.0);

        $row = new WeeklyPlannerUserRow($user);
        for ($i = 0; $i < 7; ++$i) {
            $date = $monday->modify(\sprintf('+%d days', $i));
            $day = new WeeklyPlannerDay($date, $i < 5 ? 8.0 : 0.0);
            if ($activity->coversDate($date)) {
                $day->addActivity($activity);
            }
            $row->addDay($day);
        }
        $row->addUniqueActivity($activity);

        return $row;
    }

    /**
     * @param array<int> $editable
     */
    private function twig(array $editable): Environment
    {
        $files = new FilesystemLoader();
        $files->addPath(__DIR__ . '/../../Resources/views', 'Planner');
        $stubs = new ArrayLoader([
            // the layout outputs only the page body, so neither the stylesheets nor the scripts end up in the HTML
            'page_setup.html.twig' => '{% block main %}{% endblock %}',
            'macros/widgets.html.twig' => '{% macro card_tool_button(icon, values) %}{% endmacro %}'
                . '{% macro user_avatar(user, tooltip, class) %}{% endmacro %}'
                . '{% macro nothing_found() %}{% endmacro %}',
        ]);

        $twig = new Environment(new ChainLoader([$stubs, $files]), ['strict_variables' => true]);
        // the toolbar form is not rendered (toolbarForm is null), but its tags have to compile
        $twig->addTokenParser(new FormThemeTokenParser());
        foreach (['form_start', 'form_rest', 'form_end'] as $formFunction) {
            $twig->addFunction(new TwigFunction($formFunction, static fn (): string => ''));
        }
        $twig->addFunction(new TwigFunction('path', static fn (string $route, array $params = []): string => $route . '?' . http_build_query($params)));
        $twig->addFunction(new TwigFunction('icon', static fn (string $name): string => '', ['is_safe' => ['html']]));
        $twig->addFunction(new TwigFunction('csrf_token', static fn (string $id): string => 'token'));
        $twig->addFunction(new TwigFunction('is_granted', static function (string $attribute, mixed $subject = null) use ($editable): bool {
            if ($subject instanceof PlannedActivity) {
                return \in_array($subject->getUser()?->getId(), $editable, true);
            }

            return false;
        }));
        $twig->addFilter(new TwigFilter('trans', static fn (string $id): string => $id));
        $twig->addFilter(new TwigFilter('month_name', static fn (\DateTimeInterface $date): string => $date->format('F')));
        $twig->addFilter(new TwigFilter('font_contrast', static fn (?string $color): string => '#000000'));
        $twig->addFilter(new TwigFilter('u', static fn (?string $text): UnicodeString => new UnicodeString($text ?? '')));
        $twig->addTest(new TwigTest('weekend', static fn (\DateTimeInterface $date): bool => (int) $date->format('N') >= 6));
        $twig->addTest(new TwigTest('today', static fn (\DateTimeInterface $date): bool => false));

        return $twig;
    }

    private function countIn(\DOMXPath $xpath, int $userId, string $expression): int
    {
        $nodes = $xpath->query(\sprintf('//tr[@data-user-id="%d"]/%s', $userId, $expression));
        $this->assertNotFalse($nodes);

        return $nodes->length;
    }

    /**
     * @return array<\DOMElement>
     */
    private function bars(\DOMXPath $xpath, int $userId): array
    {
        $bars = [];
        foreach ($xpath->query(\sprintf('//tr[@data-user-id="%d"]//*[contains(@class, "planner-activity ")]', $userId)) ?: [] as $node) {
            if ($node instanceof \DOMElement) {
                $bars[] = $node;
            }
        }

        return $bars;
    }
}
