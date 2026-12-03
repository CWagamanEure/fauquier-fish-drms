<?php
use PHPUnit\Framework\TestCase;

final class CampaignValidationTest extends TestCase
{
    public function test_valid_campaign_goals_are_normalized(): void
    {
        $form = campaign_form_defaults('');
        $form['name'] = 'Unit test campaign';
        $form['type'] = 'both';
        $form['cash_goal'] = '$1,250';
        $form['item_goal'] = '75';
        $form['item_unit'] = 'cans';
        $form['volunteer_goal'] = '12';
        $form['start_date'] = '2026-01-01';
        $form['end_date'] = '2026-01-31';

        $errors = campaign_form_validate($form, []);

        self::assertSame([], $errors);
        self::assertSame('1250.00', $form['cash_goal']);
        self::assertSame('75.00', $form['item_goal']);
        self::assertSame('12', $form['volunteer_goal']);
    }

    public function test_invalid_campaign_owner_goal_and_date_range_are_rejected(): void
    {
        $form = campaign_form_defaults('');
        $form['name'] = 'Invalid unit test campaign';
        $form['owner_id'] = 'not-an-available-owner';
        $form['cash_goal'] = '0';
        $form['volunteer_goal'] = '1.5';
        $form['start_date'] = '2026-03-10';
        $form['end_date'] = '2026-03-01';

        $errors = campaign_form_validate($form, []);

        self::assertContains('Choose an owner from the list.', $errors);
        self::assertContains('Cash goal must be a number greater than zero.', $errors);
        self::assertContains('Volunteer shifts must be a whole number of at least 1.', $errors);
        self::assertContains('End date must be on or after the start date.', $errors);
    }

    public function test_goals_not_used_by_campaign_type_are_cleared(): void
    {
        $form = campaign_form_defaults('');
        $form['name'] = 'Volunteer-only unit test campaign';
        $form['type'] = 'volunteers';
        $form['cash_goal'] = '500';
        $form['item_goal'] = '25';
        $form['item_unit'] = 'kits';
        $form['volunteer_goal'] = '4';

        $errors = campaign_form_validate($form, []);

        self::assertSame([], $errors);
        self::assertSame('', $form['cash_goal']);
        self::assertSame('', $form['item_goal']);
        self::assertSame('items', $form['item_unit']);
    }
}
