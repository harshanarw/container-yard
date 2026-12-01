<?php

namespace Tests\Feature\Repair;

use App\Mail\EstimateApprovalReceivedMail;
use App\Mail\EstimateIssuedMail;
use App\Mail\EstimateReminderMail;
use App\Models\ChargeCode;
use App\Models\Container;
use App\Models\Customer;
use App\Models\Damage;
use App\Models\Estimate;
use App\Models\MrCode;
use App\Models\PortalToken;
use App\Models\RepairCategory;
use App\Models\Survey;
use App\Models\TaxCode;
use App\Services\EstimateDocument;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use Tests\Support\FeatureTestCase;

/**
 * What the customer gets (docs/estimate-iicl-plan.md, section 15): the PDF,
 * their page, the approval form and the e-mails show the version as it was
 * sent, nothing internal, and the same figures; the QR code checks the
 * version it is printed on.
 */
class EstimateDocumentsTest extends FeatureTestCase
{
    private Customer $customer;

    private Container $container;

    private Survey $survey;

    protected function setUp(): void
    {
        parent::setUp();
        $this->actingAsSystemAdmin();
        Mail::fake();
        Bus::fake([\App\Jobs\SendEstimateEmailJob::class]);
        $this->customer  = Customer::factory()->create([
            'name' => 'Ocean Line', 'email' => 'line@example.com', 'contact_person' => 'Port Captain',
        ]);
        $this->container = Container::factory()->create([
            'customer_id' => $this->customer->id, 'status' => 'in_yard',
            'size' => '40', 'type_code' => 'HC', 'equipment_type_id' => null,
        ]);
        $this->survey = Survey::create([
            'survey_no' => 'SRV-D' . substr(uniqid(), -6), 'container_id' => $this->container->id,
            'container_no' => $this->container->container_no, 'size' => '40', 'type_code' => 'HC',
            'customer_id' => $this->customer->id, 'survey_type' => 'damage_survey', 'status' => 'open', 'priority' => 'normal',
        ]);
    }

    // ── Only what the customer may see ──────────────────────────────────────

    public function test_nothing_internal_reaches_the_customer(): void
    {
        $charge = ChargeCode::where('is_active', true)->firstOrFail();
        $charge->update(['code' => 'CHGSECRET', 'description' => 'Charge secret']);

        $estimate = $this->draft([[
            // Cross member, 1 ft: the tariff says 1 h x 3.50 + 3.00.
            'component_code_id' => $this->code('component', 'CMA'), 'repair_code_id' => $this->code('repair', 'GS'),
            'size' => 1, 'measure_unit' => 'lft', 'std_labor_hours' => 7.25, 'labor_rate' => 8, 'material_amount' => 2,
            'override_reason' => 'REASONSECRET', 'charge_code_id' => $charge->id,
        ] + $this->line()]);
        $estimate->lineItems()->update(['price_note' => 'NOTESECRET', 'is_default_price' => true]);
        $this->send($estimate);
        $this->post(route('estimates.revise', $estimate), ['revision_reason' => 'REVISIONSECRET']);
        $this->send($estimate);
        $estimate->refresh();
        $this->assertSame([2, 'sent'], [$estimate->version_no, $estimate->status]);
        $kept = json_encode($estimate->versions()->first()->content);
        $this->assertStringContainsString('REASONSECRET', $kept, 'Precondition: the yard keeps it.');

        foreach ($this->everyDocument($estimate) as $name => $html) {
            $this->assertStringContainsString('60.00', $html, "{$name} shows the price.");
            foreach (['SECRET', 'Charge secret', 'Default price', '6.50'] as $internal) {
                $this->assertStringNotContainsStringIgnoringCase($internal, $html, "{$name} must not show {$internal}.");
            }
        }
    }

    public function test_the_documents_stay_as_sent(): void
    {
        $damage = Damage::create([
            'survey_id' => $this->survey->id, 'severity' => 'minor', 'description' => 'Words as surveyed',
            'measure_unit' => 'nos', 'repeats' => 1, 'quantity' => 1,
        ]);
        $estimate = $this->draft([['damage_id' => $damage->id] + $this->line(50)]);
        $this->send($estimate);

        $damage->update(['description' => 'Changed later']);
        $this->customer->update(['name' => 'New Name Ltd']);
        $estimate->lineItems()->update(['component' => 'Changed line', 'line_amount' => 8642]);

        $doc = app(EstimateDocument::class)->build($estimate->fresh());
        $this->assertSame(['Words as surveyed', 'My line', 50.0, 'Ocean Line'],
            [$doc['lines'][0]['note'], $doc['lines'][0]['description'], $doc['lines'][0]['amount'], $doc['customer']]);
        foreach ($this->everyDocument($estimate->fresh()) as $name => $html) {
            $this->assertStringNotContainsString('Changed', $html, $name);
            $this->assertStringNotContainsString('8,642', $html, $name);
        }
    }

    public function test_every_document_shows_the_codes_and_the_size(): void
    {
        $estimate = $this->draft([['repeats' => 2, 'size' => 3, 'measure_unit' => 'lft'] + $this->line(50)]);
        $this->send($estimate);

        $documents = $this->everyDocument($estimate->fresh());
        unset($documents['reminder']);
        foreach ($documents as $name => $html) {
            foreach (['RB23', 'PAA', 'DT', 'SN', '2 × 3 LFT = 6 LFT', 'My line'] as $text) {
                $this->assertStringContainsString($text, $html, "{$name}: {$text}");
            }
            $this->assertStringNotContainsString('Unit Price', $html, $name);
        }
    }

    public function test_a_face_alone_is_not_described_as_the_whole_face(): void
    {
        $estimate = $this->draft([['location_cedex' => 'R'] + $this->line(50)]);

        $line = app(EstimateDocument::class)->build($estimate)['lines'][0];
        $this->assertSame(['RXXX', 'Right side'], [$line['location'], $line['location_label']]);
    }

    // ── Figures ─────────────────────────────────────────────────────────────

    /** It was a share of the whole tax, so an untaxed line carried some of a taxed one's. */
    public function test_the_approved_total_has_only_the_approved_lines_tax(): void
    {
        $taxed = TaxCode::where('is_active', true)->where('tax1_rate', '>', 0)->where('tax2_rate', '>', 0)->firstOrFail();
        $estimate = $this->draft([
            ['tax_code_id' => $taxed->id] + $this->line(100),
            ['component' => 'Untaxed'] + $this->line(200),
        ], ['tax_applicable' => 1]);
        $this->send($estimate);
        [$first, $second] = $estimate->orderedLines()->get()->all();
        $this->assertGreaterThan(0, (float) $first->tax2_amount, 'Precondition.');
        $this->assertEqualsWithDelta(0, (float) $second->tax2_amount, 0.001, 'Precondition.');

        $this->decide($estimate, $second->id, 'approved');
        $approved = app(EstimateDocument::class)->build($estimate->fresh())['decisions']['approved'];
        $this->assertSame([200.0, 0.0, 0.0, 200.0], [$approved['subtotal'], $approved['sscl'], $approved['vat'], $approved['total']]);

        $this->decide($estimate, $first->id, 'rejected');
        $doc = app(EstimateDocument::class)->build($estimate->fresh());
        $this->assertSame(['approved' => 1, 'rejected' => 1], collect($doc['decisions']['counts'])->sortKeys()->all());
        $this->get(route('portal.estimate.approval-form', $this->token($estimate)))->assertOk()
            ->assertSee('AGREED TOTAL')->assertSee('USD 200.00')->assertDontSee(number_format((float) $estimate->fresh()->grand_total, 2));
    }

    public function test_an_older_estimate_with_only_a_total_tax_uses_a_share(): void
    {
        $estimate = $this->draft([$this->line(100), $this->line(300)]);
        $estimate->update(['tax_applicable' => true, 'tax_amount' => 40, 'grand_total' => 440, 'status' => 'sent', 'sent_at' => now()]);
        $this->decide($estimate, $estimate->orderedLines()->value('id'), 'approved');

        $doc = app(EstimateDocument::class)->build($estimate->fresh());
        $this->assertSame(40.0, $doc['totals']['other_tax']);
        $this->assertSame([10.0, 110.0], [$doc['decisions']['approved']['other_tax'], $doc['decisions']['approved']['total']]);
    }

    public function test_planned_hours_are_not_shown_as_charged(): void
    {
        $estimate = $this->draft([$this->line(160), ['std_labor_hours' => 2, 'labor_rate' => 5, 'material_amount' => 1] + $this->line()]);
        $estimate->orderedLines()->first()->update(['price_is_flat' => true, 'std_labor_hours' => 9]);
        $this->send($estimate);

        $doc = app(EstimateDocument::class)->build($estimate->fresh());
        $this->assertSame([2.0, 10.0, 161.0], [$doc['totals']['hours'], $doc['totals']['labour'], $doc['totals']['material']]);
        $this->assertSame([true, 0.0], [$doc['lines'][0]['flat'], $doc['lines'][0]['hours']]);
        $this->get(route('portal.estimate.show', $this->token($estimate)))->assertSee('Flat price')->assertSee('Labour (2 h)');
    }

    public function test_an_estimate_is_valid_to_the_end_of_its_last_day(): void
    {
        $estimate = $this->draft([$this->line(10)], ['valid_until' => today()->toDateString()]);
        $this->send($estimate);
        $this->travelTo(today()->setTime(18, 0));
        $this->assertFalse($estimate->fresh()->isExpired());
        $this->get(route('portal.estimate.show', $this->token($estimate)))->assertDontSee('Please check with us that the prices still apply');

        $this->travelTo(today()->addDay()->setTime(1, 0));
        $this->assertTrue($estimate->fresh()->isExpired());
        $this->get(route('portal.estimate.show', $this->token($estimate)))->assertSee('Please check with us that the prices still apply');
    }

    // ── The PDF and the e-mails ─────────────────────────────────────────────

    public function test_the_pdf_is_a_file_for_the_estimate_and_for_each_version(): void
    {
        $estimate = $this->draft([$this->line(100)]);
        $this->assertPdf($this->get(route('estimates.pdf', $estimate)), "{$estimate->estimate_no}-DRAFT.pdf");

        $this->send($estimate);
        $this->assertPdf($this->get(route('portal.estimate.pdf', $this->token($estimate))), "{$estimate->estimate_no}.pdf");
        $this->post(route('estimates.revise', $estimate), ['revision_reason' => 'x']);
        $this->assertPdf($this->get(route('estimates.pdf', $estimate)), "{$estimate->estimate_no}-v2-DRAFT.pdf");
        $this->assertPdf($this->get(route('estimates.version-pdf', [$estimate, 1])), "{$estimate->estimate_no}.pdf");
        $this->get(route('estimates.version-pdf', [$estimate, 2]))->assertNotFound();
    }

    public function test_a_draft_pdf_says_so_and_has_nothing_to_verify(): void
    {
        $estimate = $this->draft([$this->line(100)]);
        $doc = app(EstimateDocument::class)->build($estimate);

        $this->assertNull($doc['verify_url']);
        $this->assertStringContainsString('DRAFT - NOT YET SENT', $this->pdfHtml($doc));
    }

    public function test_the_email_attaches_the_pdf_when_asked(): void
    {
        $estimate = $this->draft([$this->line(100)], ['attach_pdf' => 1]);
        $this->send($estimate);
        $mail = new EstimateIssuedMail($estimate->fresh(), $this->tokenFor($estimate), "First line\n<b>second</b>");

        $attachments = $mail->attachments();
        $this->assertCount(1, $attachments);
        $this->assertSame("{$estimate->estimate_no}.pdf", $attachments[0]->as);
        $bytes = $attachments[0]->attachWith(fn () => null, fn ($data) => $data());
        $this->assertStringStartsWith('%PDF-', $bytes);

        $html = $mail->render();
        $this->assertStringContainsString('also attached as a PDF', $html);
        $this->assertStringContainsString("First line<br />\n&lt;b&gt;second&lt;/b&gt;", $html);
        $this->assertStringContainsString('Dear Port Captain,', $html);

        $estimate->update(['attach_pdf' => false]);
        $without = new EstimateIssuedMail($estimate->fresh(), $this->tokenFor($estimate));
        $this->assertSame([], $without->attachments());
        $this->assertStringNotContainsString('attached as a PDF', $without->render());
    }

    public function test_a_revised_estimates_email_says_which_version(): void
    {
        $estimate = $this->draft([$this->line(100)]);
        $this->send($estimate);
        $this->post(route('estimates.revise', $estimate), ['revision_reason' => 'x']);
        $this->send($estimate);

        $mail = new EstimateIssuedMail($estimate->fresh(), $this->tokenFor($estimate));
        $this->assertStringContainsString('version 2', $mail->envelope()->subject);
        $this->assertStringContainsString('It replaces the earlier version.', $mail->render());
    }

    /** The time was the yard's, labelled UTC: 5.5 hours later than the link really ends. */
    public function test_the_links_end_names_the_yards_time_zone(): void
    {
        $estimate = $this->draft([$this->line(100)]);
        $this->send($estimate);
        $token = $this->tokenFor($estimate);
        $shown = $token->expires_at->format('d M Y, H:i') . ' (' . config('app.timezone') . ' time)';

        foreach ([
            $this->get(route('portal.estimate.show', $token->token))->getContent(),
            (new EstimateIssuedMail($estimate->fresh(), $token))->render(),
            (new EstimateReminderMail($estimate->fresh(), $token))->render(),
        ] as $html) {
            $this->assertStringContainsString($shown, $html);
            $this->assertStringNotContainsString(' UTC', $html);
        }
    }

    public function test_a_reminder_goes_only_while_the_customer_is_deciding(): void
    {
        $estimate = $this->draft([$this->line(100)]);
        $this->post(route('estimates.send-reminder', $estimate))->assertSessionHas('error');
        $this->get(route('estimates.show', $estimate))->assertDontSee('Send Reminder');

        $this->send($estimate);
        $this->get(route('estimates.show', $estimate))->assertSee('Send Reminder');
        $this->decide($estimate, $estimate->lineItems()->value('id'), 'approved');
        $this->post(route('estimates.send-reminder', $estimate))->assertSessionHas('error');
        Mail::assertNothingSent();
    }

    public function test_the_yard_is_told_what_was_approved(): void
    {
        $estimate = $this->draft([$this->line(100), $this->line(250)]);
        $this->send($estimate);
        [$first, $second] = $estimate->orderedLines()->pluck('id')->all();
        $this->decide($estimate, $first, 'approved');
        $this->decide($estimate, $second, 'amended');

        $html = (new EstimateApprovalReceivedMail($estimate->fresh(), 'partially_approved'))->render();
        $this->assertStringContainsString('1 approved, 1 change requested', $html);
        $this->assertMatchesRegularExpression('/USD 100\.00\s+of 350\.00/', $html);
        $this->assertStringContainsString(route('estimates.show', $estimate), $html);
    }

    // ── The customer's page ─────────────────────────────────────────────────

    public function test_the_page_offers_decisions_only_on_open_lines(): void
    {
        $estimate = $this->draft([['component' => 'Panel "A" <b>bold</b>'] + $this->line(100), $this->line(250)]);
        $this->send($estimate);
        [$first, $second] = $estimate->orderedLines()->pluck('id')->all();
        $token = $this->token($estimate);
        $url = fn (int $line) => route('portal.estimate.line-action', [$token, $line]);

        $page = $this->get(route('portal.estimate.show', $token))->assertOk()
            ->assertSee('0 of 2 decided')->assertSee('Approve all lines')->assertDontSee('<b>bold</b>', false);
        $this->assertSame(1, substr_count($page->getContent(), 'class="modal fade"'), 'One window for every decision.');
        $this->assertSame(3, substr_count($page->getContent(), $url($first)));

        $this->decide($estimate, $first, 'rejected', 'Not our damage');
        $page = $this->get(route('portal.estimate.show', $token))
            ->assertSee('1 of 2 decided')->assertSee('Not our damage')->assertSee('Approve remaining lines');
        $this->assertSame([0, 3], [substr_count($page->getContent(), $url($first)), substr_count($page->getContent(), $url($second))]);

        $this->decide($estimate, $second, 'approved');
        $this->get(route('portal.estimate.show', $token))->assertSee('Partly approved')->assertDontSee('id="decideModal"', false);
    }

    public function test_photos_are_offered_only_when_the_estimate_includes_them(): void
    {
        \App\Models\SurveyPhoto::create(['survey_id' => $this->survey->id, 'photo_path' => 'x.jpg', 'uploaded_by' => auth()->id()]);
        $estimate = $this->draft([$this->line(100)], ['attach_photos' => 1]);
        $this->send($estimate);
        $this->get(route('portal.estimate.show', $this->token($estimate)))->assertSee('Survey photos (1)');

        $estimate->update(['attach_photos' => false]);
        $this->get(route('portal.estimate.show', $this->token($estimate)))->assertDontSee('Survey photos');
    }

    // ── The QR code ─────────────────────────────────────────────────────────

    /** It showed whatever the estimate held now, an unsent draft's total included, as authentic. */
    public function test_the_qr_code_checks_the_version_it_is_printed_on(): void
    {
        $estimate = $this->draft([$this->line(100)]);
        $this->get(EstimateDocument::verifyUrl($estimate, 1))->assertNotFound()->assertDontSee('100.00');
        $this->send($estimate);
        $qr = app(EstimateDocument::class)->build($estimate->fresh())['verify_url'];
        $this->get($qr)->assertOk()->assertSee('Authentic')->assertSee('USD 100.00')->assertSee('Awaiting Decision');

        // Being revised: still what was sent, never the draft.
        $this->post(route('estimates.revise', $estimate), ['revision_reason' => 'x']);
        $line = $estimate->lineItems()->sole();
        $this->put(route('estimates.update', $estimate), $this->payload([['id' => $line->id] + $this->line(4321)]))->assertSessionHasNoErrors();
        $this->get($qr)->assertOk()->assertSee('USD 100.00')->assertSee('A new one is being prepared')->assertDontSee('4,321');
        $this->get(EstimateDocument::verifyUrl($estimate, 2))->assertNotFound()->assertDontSee('4,321');
        $old = URL::signedRoute('documents.verify', ['type' => 'estimate', 'id' => $estimate->id]);
        $this->get($old)->assertOk()->assertSee('USD 100.00')->assertDontSee('4,321');

        $this->send($estimate);
        $this->get($qr)->assertSee('USD 100.00')->assertSee('replaced by version 2');
        $this->get(EstimateDocument::verifyUrl($estimate, 2))->assertOk()->assertSee('USD 4,321.00')->assertDontSee('replaced by');
        $this->get($old)->assertOk()->assertSee('USD 4,321.00');

        // Another version's number cannot be put in the link.
        $this->get(str_replace('version=1', 'version=2', $qr))->assertForbidden();
    }

    public function test_a_revision_cancelled_before_it_was_sent_is_never_authentic(): void
    {
        $estimate = $this->draft([$this->line(100)]);
        $this->send($estimate);
        $this->post(route('estimates.revise', $estimate), ['revision_reason' => 'x']);
        $this->post(route('estimates.cancel', $estimate), ['cancel_reason' => 'x'])->assertSessionHas('success');

        $this->get(EstimateDocument::verifyUrl($estimate, 2))->assertNotFound();
        $this->get(EstimateDocument::verifyUrl($estimate, 1))->assertOk()->assertSee('This estimate was cancelled.');
        $this->assertNull(app(EstimateDocument::class)->build($estimate->fresh())['verify_url']);
    }

    public function test_an_estimate_sent_before_versions_were_kept_is_still_verified(): void
    {
        $estimate = $this->draft([$this->line(100)]);
        $estimate->update(['status' => 'sent', 'sent_at' => now()]);

        $this->get(URL::signedRoute('documents.verify', ['type' => 'estimate', 'id' => $estimate->id]))->assertOk()->assertSee('USD 100.00');
        $this->get(EstimateDocument::verifyUrl($estimate, 1))->assertOk()->assertSee('USD 100.00');
    }

    // ── Fixtures ────────────────────────────────────────────────────────────

    private function code(string $type, string $code): int
    {
        return (int) MrCode::where('type', $type)->where('code', $code)->valueOrFail('id');
    }

    /** A complete line, priced by hand. */
    private function line(float $amount = 0): array
    {
        return [
            'location_cedex' => 'RB23', 'component_code_id' => $this->code('component', 'PAA'),
            'damage_code_id' => $this->code('damage', 'DT'), 'repair_code_id' => $this->code('repair', 'SN'),
            'responsibility_code_id' => $this->code('responsibility', 'U'),
            'repeats' => 1, 'measure_unit' => 'nos', 'component' => 'My line',
            'price_typed' => 1, 'material_amount' => $amount,
            'repair_category_id' => RepairCategory::query()->value('id'),
        ];
    }

    private function payload(array $lines, array $over = []): array
    {
        return $over + [
            'survey_id' => $this->survey->id, 'container_id' => $this->container->id, 'customer_id' => $this->customer->id,
            'estimate_date' => today()->toDateString(), 'valid_until' => today()->addMonth()->toDateString(),
            'currency' => 'USD', 'exchange_rate' => 1, 'tax_applicable' => 0, 'priority' => 'normal',
            'attach_pdf' => 0, 'attach_photos' => 0, 'line_items' => $lines,
        ];
    }

    private function draft(array $lines, array $over = []): Estimate
    {
        $this->post(route('estimates.store'), $this->payload($lines, $over))->assertSessionHasNoErrors();

        return Estimate::where('container_id', $this->container->id)->latest('id')->firstOrFail();
    }

    private function send(Estimate $estimate): void
    {
        $this->post(route('estimates.send', $estimate), ['send_to_email' => 'line@example.com', 'confirm_defaults' => 1])
            ->assertSessionHas('success');
    }

    private function tokenFor(Estimate $estimate): PortalToken
    {
        return PortalToken::generate($estimate, 'line@example.com', 30)->refresh();
    }

    private function token(Estimate $estimate): string
    {
        return $this->tokenFor($estimate)->token;
    }

    private function decide(Estimate $estimate, int $lineId, string $decision, ?string $notes = null): void
    {
        $this->post(route('portal.estimate.line-action', [$this->token($estimate), $lineId]), [
            'action' => $decision, 'notes' => $notes, 'approver_name' => 'Line Officer', 'approver_designation' => 'M&R Manager',
        ])->assertSessionHas('success');
    }

    /** The PDF's text, before dompdf compresses it. */
    private function pdfHtml(array $doc): string
    {
        return view('estimates.pdf', ['doc' => $doc, 'company' => \App\Models\CompanySetting::current()])->render();
    }

    /** @return array<string, string> everything the customer is sent or shown, as HTML */
    private function everyDocument(Estimate $estimate): array
    {
        $token = $this->tokenFor($estimate);

        return [
            'PDF'           => $this->pdfHtml(app(EstimateDocument::class)->build($estimate)),
            'page'          => $this->get(route('portal.estimate.show', $token->token))->assertOk()->getContent(),
            'approval form' => $this->get(route('portal.estimate.approval-form', $token->token))->assertOk()->getContent(),
            'e-mail'        => (new EstimateIssuedMail($estimate, $token))->render(),
            'reminder'      => (new EstimateReminderMail($estimate, $token))->render(),
        ];
    }

    private function assertPdf(\Illuminate\Testing\TestResponse $response, string $filename): void
    {
        $response->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->assertStringStartsWith('%PDF-', $response->getContent());
        $this->assertStringContainsString($filename, $response->headers->get('Content-Disposition'));
    }
}
