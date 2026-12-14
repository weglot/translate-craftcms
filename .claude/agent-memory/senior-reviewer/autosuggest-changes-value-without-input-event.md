---
name: autosuggest-changes-value-without-input-event
description: Craft's forms.autosuggestField (Vue) sets its value without an `input` event and a mouse pick leaves focus on .autosuggest-container — CP JS must tie state to the value checked.
type: feedback
---

Found reviewing BUL-640 (`src/resources-src/js/admin.js`). The Vue component mounts in a `{% js %}` block (`POS_READY`), after bundle JS (`POS_END`), so a load-time `querySelector` finds only the disabled `-preview` input. Arrow keys, Enter and mouse selection set the value through Vue (`setChangeItem`) with no native `input` event. A mouse pick moves focus to `.autosuggest-container` (`tabindex="-1"`), so the input's `focusout` fires on the half-typed text and no later `focusout` fires on the input. Enter is `preventDefault`ed while the suggestion list is open. `inputAttributes` does reach the real input (merged into `inputProps`).

**How to apply:** CP JS around an autosuggest field looks the input up lazily, stores the value each verdict was computed for (`validatedValue`) and treats a different current value as unchecked, skips `focusout` whose `relatedTarget` is inside the container, and also validates when focus leaves the container. A load-time reference or an `input`-event-only reset → 🟡.
