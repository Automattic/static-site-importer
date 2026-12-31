# Forms and provider presentation

How SSI maps source forms onto a form provider (Jetpack by default), which layer owns form styling, and how provider adapters route captured presentation onto rendered provider markup.

## Form provider mapping

Jetpack form materialization prepares normalized controls, topology, provider layout/presentation destinations, and bounded receipt losses as a `Static_Site_Importer_Form_Mapping_Plan`. The plan resolves one mapped/declined decision before final form serialization; runtime binding and report projection consume that same decision. Visual-state collection reads the admitted plan without serializing a provider form.

The existing `static_site_importer_form_receipt_loss_accepted` waiver filter receives the complete proposed emission row, including markup and overlays. When that filter is installed and a loss needs its decision, the plan lazily serializes the proposal and reuses those exact bytes for the final report. Declined proposals remain report evidence and do not become runtime bindings.

A file upload maps to Jetpack's file field only when the site can accept uploads. That field takes its own fixed file types, so an optional upload the source limits with `accept` is left out and reported by name (`jetpack_file_field_accepts_fixed_types`), and the other fields stay editable. A required upload limited the same way keeps the whole form as source HTML.

A form whose producer declares `steps` (`generic/form-steps/v1`) maps to Jetpack's own form steps: one step per declared panel, with Jetpack's progress indicator and navigation. A completion panel becomes the form's confirmation message. When the fields cannot be divided among the declared steps, or the installed Jetpack has no step blocks, the form keeps its flat mapping and records `provider_form_steps_unrepresentable`. Confirmation or navigation content that plain text cannot carry is recorded as `provider_form_step_content_omitted`.

Submitted choice forms can stay editable while still needing a working way to save answers. Those imports complete successfully with a `form_submission_setup_required` finding; their reports explain the setup needed. Forms without a submit control keep their existing handling.

Run `php tests/smoke-form-mapping-plan.php` for the phase-ordering, waiver, and loss-overflow contract, and the form-materializer smoke/topology and rendered-layout suites for output and presentation coverage. Form test runtime requirements are in [CONTRIBUTING.md](../../CONTRIBUTING.md#form-tests).

## Editing form text in a locked section

Blocks Engine locks an imported page section with `templateLock: contentOnly`, where the editor disables every block that declares no content attribute. Jetpack declares its choice text as content but not its label or placeholder text, so the form runtime packaged with the import gives `jetpack/label`, `jetpack/input` and `jetpack/phone-input` that role in the editor. A role Jetpack declares itself is kept, and saved markup and the front end do not change. Form settings and field structure stay locked until the owner edits the section's layout.

## Form style ownership

The validated form presentation graph is the source of authored control and
label facts. Its target map routes those properties to the provider element
that owns the corresponding rendered box, and the existing provider overlay
compiles both base and conditional facts. Do not add parallel form CSS or
inline style resets for properties represented by that graph: doing so can
override source facts, including shorthand/longhand cascades and responsive
patches. Provider-default resets are retained, emitted before authored facts,
and skipped for an explicitly owned property at that destination.

Provider defaults should be released only for properties that the source did
not own. Responsive graph patches must remain property-scoped; a patch to one
property must not reset unrelated base facts. The submit control's min-height
reset is scoped to the inner control; source layout min-height on the form
wrapper remains a separate graph target. Runtime projection does not inject
inline min-height declarations on either element. Existing inline styles pass
through unchanged.

Blocks Engine currently emits at most 16 class tokens for context items and
submit presentation. SSI normalization must not truncate that producer-bounded
set to eight. A class is not proof that it owns any particular property.
Class-bearing context keeps resolved normalized styles in a deterministic
per-item identity class and emits those facts as a scoped low-specificity
fallback through the existing provider overlay. The selector uses only one
specificity class (the retained owner class); its identity and form scope are
inside `:where()`. The stylesheet materializer places fallback rules before
source author CSS, so equal-specificity author class rules and more-specific
base/media selectors override only the properties they declare. This depends
on the source stylesheet being retained and this ordering; selectors with
greater specificity are supported, while there is no property-ownership
inference from a class token. Classless context keeps the existing inline
block-style serialization. Frontend and editor fallbacks are separate
validated fields and share the overlay byte limits. The neutral fixture
verifies ancestor-resolved font-family/line-height fallback with an author
responsive font-size patch that changes only size, in both projections, at
390, 768, 1440, and 1600px. Interleaved context is not placed as a
before/after block; SSI retains its bounded omitted-item count so the loss is
visible instead of silent.

The neutral transformer fixture confirms producer evidence for in-form
heading/paragraph text, class tokens (including tokens after position eight),
resolved base typography, and an explicit `unrepresented_context` list for
copy between controls. SSI now retains the omitted-item count. The same
producer fixture demonstrates a wrapper gap: its inline `min-height` on the
submit-parent div is absent from serialized `layout_graph.nodes`.

The pinned Blocks Engine v0.26.7 `FormLayoutGraphBuilder` v2 contract lists
`width` and `height`, but not `min-height`, in both `PROPERTIES` and
`LAYOUT_KEYS`; SSI therefore rejects a v2 `min_height` fact rather than
quietly widening only the consumer contract. That wrapper fact requires a
paired producer schema/normalizer update and dependency revision before SSI
can project it. No wrapper value is inferred from site identity or
screenshots. A paired extension must carry bounded node identity, source
selector/path/hash provenance, parent/order relation, a per-property base
value, and property-scoped media patches. Then the existing graph and target
map can project it without site-specific CSS.

## Item sizing of a replaced wrapper

A form with copy beside its controls stays a page group, and the provider form
replaces only the wrapper around the controls. When that wrapper is an item of
a flex or grid row, the provider container takes the wrapper's item sizing, and
the wrapper's own copy inside the provider form is released so a percentage
applies once. The same rule holds one level down: a flex item text control's
percentage width is its share of the source row, so the provider field wrapper
takes it and the control fills that wrapper.

## Provider presentation destinations

The source presentation graph describes controls and labels independently of the
destination provider. A provider adapter maps each source role to one or more
rendered destinations. The shared overlay compiler validates and projects that
map; provider markup knowledge stays in the adapter.

Jetpack form scopes use the source form ID as a slug when available, or
`contact` otherwise. The slug is at most 20 characters, cut between words where
possible, because every overlay selector repeats it and the overlay has a byte
budget. A per-slug ordinal keeps different presentations
separate across the import. Forms whose generated CSS is the same share one
scope, named after the first of them, and so one stylesheet. This holds on one
page and across routes, even when their wording, source IDs or engine classes
differ. Node hooks include the same slug and ordinal, then the role
and source control position, such as `ssi-form__contact_1__field-0` and
`ssi-form__contact_1__submit-2`. Two forms with different CSS do not share a node
hook merely because their controls have the same role and position.

Each `presentation_targets` entry has a control `index` and `destinations`:

```json
{
  "index": 0,
  "destinations": [
    {
      "role": "control",
      "selector": ".ssi-form-contact--1 .ssi-form__contact_1__control-0",
      "properties": ["background_color", "padding_block_start"],
      "aliases": {"background_color": "--provider-input-background"}
    }
  ]
}
```

- `properties` selects captured facts for a destination. An empty list selects
  none, making a destination with only structural resets possible.
- `aliases` additionally projects a selected fact to an adapter-declared CSS
  variable. Values still pass the common presentation-value validator.
- `resets` neutralizes provider-added structure using a bounded property set.
  These are adapter decisions, separate from captured source facts.
- Optional `priority: "important"` establishes an explicit adapter override of
  provider resets. Priority is not accepted inside source property values.
- All destinations remain within the generated form scope. Output is validated
  again before stylesheet admission.
- Every captured property must have a destination; incomplete mappings produce
  a loss instead of silently dropping presentation.

Flat `control` and `label` targets normalize to a destination containing all
supported source properties. New adapters emit explicit destination lists.

### Composite Fields

Jetpack's phone renderer contains a country selector, a search input, a telephone
value input, and a hidden submitted value. Its adapter assigns role-qualified
generated hooks to the rendered shell, primary value, and restored value carrier.
The country search is not the primary input even though it appears first.

Auxiliary ownership and source containment are distinct: a country-selector
branch belongs to a phone field, but its source wrappers belong around the
provider prefix, not around the telephone value. Wrapper reconstruction preserves
those separate branches and retains provider interactivity attributes.

A source button counts as the country selector when its accessible name names
both the phone field and a country or calling code. The provider's picker then
replaces it, and a painted box that held only the button and the number input is
drawn around the provider control, below the caption. A box that also holds the
caption, other copy or another control keeps its place.

A trigger that draws one single-colour icon and then its arrow, with no caption,
has no country selected. The front-end overlay draws that icon where Jetpack
paints the flag, at the source size and colour, and gives Jetpack's arrow the
space the source arrow held. The rules apply only while Jetpack's dial code is
empty, so a chosen country's flag shows alone. A lone drawing (icon or arrow) or
a multi-colour one (possibly a flag) names no icon, and the field is unchanged.

The generated companion carries this runtime projection, so the imported site
does not need Static Site Importer to remain installed.
