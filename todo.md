# NMI PCI Pro — pending work

## Open

- [ ] **Wallet payment in the browser.** Browser test on woosub, 2026-12-02, passed for classic checkout with Collect.js (order 579), block checkout (580), Direct Post with no Public Tokenization Key (581; the block checkout correctly hides NMI then), capture on status change (582), void on cancel (583) and a partial refund (579), all in the NMI sandbox. The Apple Pay and Google Pay buttons render with this plugin as the processor, but no wallet payment was made: pay once with Google Pay (Chrome) and Apple Pay (Safari), on woosub with this plugin active instead of NMI Enterprise, or on labs `/woo/`, where this is on `staging`.
