<?php
use PHPUnit\Framework\TestCase;

final class OutreachValidationTest extends TestCase
{
    public function test_valid_outreach_channels_and_counts_are_accepted(): void
    {
        $form = outreach_form_blank('');
        $form['channels'] = ['facebook', 'linkedin'];
        $form['urls'] = [
            'facebook' => 'https://example.test/fishnet',
            'linkedin' => 'https://example.test/linkedin',
        ];
        $form['posted_on'] = date('Y-m-d');
        $form['posted_by'] = '';
        $form['caption'] = 'Unit test outreach post';
        $form['reach'] = '1,250';
        $form['likes'] = '25';
        $form['shares'] = '3';
        $form['comments'] = '0';

        $errors = outreach_form_validate($form, [], []);

        self::assertSame([], $errors);
        self::assertSame(['facebook', 'linkedin'], $form['channels']);
        self::assertSame('1250', $form['reach']);
        self::assertSame('25', $form['likes']);
    }

    public function test_missing_channel_invalid_link_and_invalid_counts_are_rejected(): void
    {
        $form = outreach_form_blank('');
        $form['channels'] = ['facebook'];
        $form['urls'] = ['facebook' => 'javascript:alert(1)'];
        $form['posted_on'] = date('Y-m-d');
        $form['posted_by'] = '';
        $form['reach'] = '-1';

        $errors = outreach_form_validate($form, [], []);

        self::assertContains('Facebook: enter a full link starting with http:// or https://.', $errors);
        self::assertContains('Reach must be a whole number of 0 or more.', $errors);
    }

    public function test_outreach_requires_at_least_one_channel(): void
    {
        $form = outreach_form_blank('');
        $form['channels'] = [];
        $form['posted_on'] = date('Y-m-d');
        $form['posted_by'] = '';

        $errors = outreach_form_validate($form, [], []);

        self::assertContains('Choose at least one channel.', $errors);
    }
}
