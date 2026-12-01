<?php
use PHPUnit\Framework\TestCase;

final class DonorValidationTest extends TestCase
{
    private function donorForm(): array
    {
        return [
            'type' => 'Individual',
            'first' => 'Avery',
            'middle' => '',
            'last' => 'Example',
            'org_name' => '',
            'email' => 'avery@example.test',
            'phone' => '540-555-0199',
            'preferred' => 'Email',
            'street' => '',
            'city' => '',
            'state' => 'VA',
            'zip' => '20186',
            'volunteer' => 0,
            'email_updates' => 1,
            'mail_receipts' => 0,
            'do_not_contact' => 0,
            'contacts' => [],
            'primary_contact' => 0,
        ];
    }

    public function test_valid_individual_donor_is_accepted_and_phone_is_normalized(): void
    {
        $form = $this->donorForm();

        $errors = donor_form_validate($form);

        self::assertSame([], $errors);
        self::assertSame('(540) 555-0199', $form['phone']);
    }

    public function test_invalid_donor_fields_are_rejected(): void
    {
        $form = $this->donorForm();
        $form['first'] = '';
        $form['email'] = 'not-an-email';
        $form['phone'] = '123';
        $form['state'] = 'XX';
        $form['zip'] = '12AB';

        $errors = donor_form_validate($form);

        self::assertContains('First name is required.', $errors);
        self::assertContains('Enter a valid email address.', $errors);
        self::assertContains('Phone number must have 10 digits.', $errors);
        self::assertContains('Choose a valid state.', $errors);
        self::assertContains('ZIP code must be 5 digits.', $errors);
    }

    public function test_organization_requires_an_organization_name(): void
    {
        $form = $this->donorForm();
        $form['type'] = 'Organization';
        $form['first'] = '';
        $form['last'] = '';
        $form['org_name'] = '';

        $errors = donor_form_validate($form);

        self::assertContains('Organization name is required.', $errors);
    }
}
