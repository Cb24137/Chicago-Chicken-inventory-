<?php

namespace Tests\Concerns;

use App\Models\Purchase;
use App\Models\User;
use DOMDocument;
use DOMXPath;
use Illuminate\Testing\TestResponse;

// C5/C6: purchase-order edits and supplier decisions carry the version of the
// order the page showed. These helpers read that version from the real pages,
// exactly as a browser would send it, so tests send what a person would.
// (Null when the page has no version field.)
trait ReadsOrderVersions
{
    // PUT the order form as sent from the order's edit page, which the
    // signed-in user opens first (so the form carries that page's version)
    protected function putFromEditForm(Purchase $order, array $form): TestResponse
    {
        return $this->put(route('purchases.update', $order), $this->withEditFormVersion($order, $form));
    }

    // The order form plus the version its edit page carries, read as $staff
    // (default: the signed-in user)
    protected function withEditFormVersion(Purchase $order, array $form, ?User $staff = null): array
    {
        return $form + ['version' => $this->editFormVersion($order, $staff)];
    }

    // A supplier's Approve or Reject as sent from the order's page, which the
    // signed-in supplier opens first (so it carries that page's version)
    protected function supplierDecision(Purchase $order, array $data = []): array
    {
        return $data + ['version' => $this->supplierPageVersion($order)];
    }

    // The version in the staff edit form, opened afresh. A browser follows
    // the redirect after a failed save, so input flashed for that page never
    // reaches a page opened later; tests that skip the redirect drop it here.
    protected function editFormVersion(Purchase $order, ?User $staff = null): ?string
    {
        $this->app['session.store']->forget('_old_input');

        $html = $this->actingAs($staff ?? auth()->user())
            ->get(route('purchases.edit', $order))
            ->assertOk()
            ->getContent();

        return $this->versionFieldIn($html, '//form[@data-purchase-form]//input[@name="version"]');
    }

    // The version the supplier's order page sends with Approve and Reject,
    // read as $supplier (default: the signed-in user)
    protected function supplierPageVersion(Purchase $order, ?User $supplier = null): ?string
    {
        $this->app['session.store']->forget('_old_input');   // opened afresh, as above

        $html = $this->actingAs($supplier ?? auth()->user())
            ->get(route('supplier.orders.show', $order))
            ->assertOk()
            ->getContent();

        return $this->versionFieldIn($html, '//form[@data-decision-form]//input[@name="version"]');
    }

    // The value of the first field matching $path, or null if there is none
    private function versionFieldIn(string $html, string $path): ?string
    {
        $document = new DOMDocument();
        libxml_use_internal_errors(true);
        $document->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();

        $field = (new DOMXPath($document))->query($path)->item(0);

        return $field?->getAttribute('value');
    }
}
