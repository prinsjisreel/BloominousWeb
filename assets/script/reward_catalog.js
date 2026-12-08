/**
 * BLOOMINOUS - Rewards Catalog for the WEB checkout.
 * The twin of BloominousApp's reward_catalog.dart + voucher.dart. Keep them in step:
 *   - promos      : discount_percentage, points_cost, required_spend, expiry_date
 *   - redemptions : the customer's vouchers (the document id is the code, never shown)
 *   - discount    = items subtotal x percentage. Delivery is never discounted.
 *   - ONE voucher per order. required_spend is checked against THIS order.
 * submit_order.php checks everything again before the order is saved.
 */
window.BloomRewards = (function () {
    'use strict';

    // ---------- State ----------
    let db = null;
    let uid = null;
    let onChange = () => {};          // tells the checkout to redraw its totals
    let blockedReason = () => '';     // non-empty = the catalog can't be opened now
    let toast = message => alert(message);

    let subtotal = 0;                 // items total of this checkout
    let points = 0;
    let rewards = [];                 // promos that can be redeemed with points
    let owned = [];                   // unused vouchers: {code, percent, minSpend}
    let selected = null;              // the voucher chosen for this order
    let busyId = null;                // reward being redeemed right now
    let loadError = '';

    // ---------- Small helpers ----------
    const peso = v => '₱' + Number(v).toLocaleString('en-PH', {
        minimumFractionDigits: v % 1 === 0 ? 0 : 2, maximumFractionDigits: 2
    });
    const title = percent => `${percent}% Off Voucher`;
    const meets = minSpend => minSpend <= 0 || subtotal >= minSpend;
    const shortfall = minSpend => `Add ${peso(minSpend - subtotal)} more to use this`;
    const discountOf = percent => Math.round(subtotal * percent) / 100;

    // A date stays valid through the END of that day (shop's time zone).
    function isExpired(date) {
        if (typeof date !== 'string' || !/^\d{4}-\d{2}-\d{2}/.test(date)) return false;
        const today = new Date().toLocaleDateString('en-CA', { timeZone: 'Asia/Manila' });
        return today > date.slice(0, 10);
    }

    // Same shape as the app: BLOOM-XXXX-XXXX, without look-alike characters.
    function newCode() {
        const chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';
        const bytes = crypto.getRandomValues(new Uint8Array(8));
        const part = Array.from(bytes, b => chars[b % chars.length]).join('');
        return `BLOOM-${part.slice(0, 4)}-${part.slice(4)}`;
    }

    function el(tag, className, text) {
        const node = document.createElement(tag);
        if (className) node.className = className;
        if (text !== undefined) node.textContent = text;
        return node;
    }

    // ---------- The "Reward Voucher" box on the checkout page ----------
    function renderPickBox() {
        const heading = document.getElementById('rewardPickTitle');
        const sub = document.getElementById('rewardPickSub');
        if (!heading || !sub) return;

        if (!selected) {
            heading.textContent = 'Select a reward';
            sub.textContent = 'Tap to open the Rewards Catalog';
            return;
        }
        heading.textContent = title(selected.percent);
        sub.textContent = meets(selected.minSpend)
            ? `Applied. You save ${peso(discountOf(selected.percent))}`
            : `Not applied. ${shortfall(selected.minSpend)}`;
    }

    // ---------- The catalog window ----------
    function buildModal() {
        if (document.getElementById('rewardModal')) return;

        const modal = el('div', 'fixed inset-0 z-[60] bg-black/40 backdrop-blur-sm hidden flex items-center justify-center p-4');
        modal.id = 'rewardModal';
        modal.innerHTML = `
            <div class="bg-white rounded-3xl w-full max-w-xl overflow-hidden shadow-2xl flex flex-col max-h-[85vh]">
                <div class="p-6 border-b border-gray-100">
                    <div class="flex justify-between items-center gap-3">
                        <h3 class="text-lg font-black uppercase tracking-wide text-[#f59e0b] flex-1">Rewards Catalog</h3>
                        <span id="rewardPoints" class="px-3 py-1.5 rounded-full bg-amber-50 text-[#f59e0b] text-xs font-black">0 Points</span>
                        <button type="button" id="rewardCloseBtn" class="text-gray-400 hover:text-red-500" aria-label="Close">
                            <i class="fa-solid fa-xmark text-lg"></i>
                        </button>
                    </div>
                    <p class="text-xs text-gray-400 mt-2">Choose one reward for this order.</p>
                </div>
                <div id="rewardList" class="flex-1 overflow-y-auto p-5 space-y-3"></div>
            </div>`;
        document.body.appendChild(modal);

        modal.addEventListener('click', e => { if (e.target === modal) close(); });
        document.getElementById('rewardCloseBtn').addEventListener('click', close);
        document.addEventListener('keydown', e => { if (e.key === 'Escape') close(); });
    }

    function card({ name, desc, lines, enabled, label, onClick }) {
        const box = el('div', 'flex items-center gap-4 p-4 rounded-2xl border border-gray-200 bg-gray-50');
        const icon = el('div', `w-12 h-12 rounded-full flex items-center justify-center flex-shrink-0 ${enabled ? 'bg-amber-100 text-[#f59e0b]' : 'bg-gray-100 text-gray-400'}`);
        icon.appendChild(el('i', 'fa-solid fa-ticket'));

        const text = el('div', 'flex-1 min-w-0');
        text.appendChild(el('p', 'text-sm font-bold text-gray-800', name));
        text.appendChild(el('p', 'text-[11px] text-gray-500 mt-1', desc));
        lines.forEach(line => text.appendChild(
            el('p', `text-xs font-bold mt-1 ${enabled ? 'text-[#7B79F2]' : 'text-gray-400'}`, line)));

        const button = el('button', `px-4 py-2 rounded-xl text-[11px] font-black ${enabled ? 'bg-[#f59e0b] text-white' : 'bg-gray-200 text-gray-500 cursor-not-allowed'}`, label);
        button.type = 'button';
        button.disabled = !enabled;
        button.addEventListener('click', onClick);

        box.append(icon, text, button);
        return box;
    }

    function renderList() {
        const list = document.getElementById('rewardList');
        if (!list) return;
        document.getElementById('rewardPoints').textContent = `${points} Points`;
        list.textContent = '';

        if (loadError) list.appendChild(el('p', 'text-xs font-bold text-red-500 text-center', loadError));

        // Vouchers already paid for (no codes shown).
        owned.forEach(v => {
            const applied = selected && selected.code === v.code;
            list.appendChild(card({
                name: title(v.percent),
                desc: 'Already redeemed. No points needed.',
                lines: [applied && meets(v.minSpend) ? 'Applied to this order'
                    : meets(v.minSpend) ? 'Ready to use' : shortfall(v.minSpend)],
                enabled: !busyId && (applied || meets(v.minSpend)),
                label: applied ? 'REMOVE' : 'USE',
                onClick: () => { selected = applied ? null : v; close(); refresh(); }
            }));
        });

        // Rewards that cost points.
        rewards.forEach(r => {
            const lines = [`${r.cost} Points Required`];
            if (r.minSpend > 0) {
                lines.push(`Min spend: ${peso(r.minSpend)}`);
                lines.push(meets(r.minSpend) ? 'This order qualifies' : shortfall(r.minSpend));
            }
            list.appendChild(card({
                name: title(r.percent),
                desc: r.expiry
                    ? `Get ${r.percent}% off your next bouquet purchase. Valid until ${r.expiry}.`
                    : `Get ${r.percent}% off your next bouquet purchase.`,
                lines,
                enabled: !busyId && points >= r.cost && meets(r.minSpend),
                label: busyId === r.id ? '...' : meets(r.minSpend) ? 'REDEEM' : 'LOCKED',
                onClick: () => redeem(r)
            }));
        });

        if (!owned.length && !rewards.length && !loadError) {
            list.appendChild(el('p', 'text-sm text-gray-400 text-center py-8', 'No rewards available right now. Check back soon!'));
        }
    }

    // Redraw everything this file owns, then let the checkout redo its total.
    function refresh() {
        renderList();
        renderPickBox();
        onChange();
    }

    function open() {
        const reason = blockedReason();
        if (reason) return toast(reason, 'error');
        if (!uid) return toast('Still signing you in. Please try again in a moment.', 'error');
        if (subtotal <= 0) return toast('Your cart is empty.', 'error');
        renderList();
        document.getElementById('rewardModal').classList.remove('hidden');
    }

    function close() {
        document.getElementById('rewardModal')?.classList.add('hidden');
    }

    // ---------- Spend points: all-or-nothing, same as the app ----------
    async function redeem(reward) {
        if (!confirm(`Spend ${reward.cost} points on "${title(reward.percent)}" and apply it to this order? If you don't finish the order, the voucher stays saved for later.`)) return;

        busyId = reward.id;
        loadError = '';
        renderList();

        const customerRef = db.collection('customers').doc(uid);
        const promoRef = db.collection('promos').doc(reward.id);
        const code = newCode();

        try {
            const voucher = await db.runTransaction(async tx => {
                // Read the current truth INSIDE the transaction.
                const customerSnap = await tx.get(customerRef);
                const promoSnap = await tx.get(promoRef);
                if (!customerSnap.exists) throw new Error('Your account could not be found. Please try again.');
                if (!promoSnap.exists) throw new Error('This reward is no longer available.');

                const promo = promoSnap.data();
                const cost = Math.trunc(Number(promo.points_cost) || 0);
                const percent = Math.trunc(Number(promo.discount_percentage) || 0);
                const minSpend = Number(promo.required_spend) || 0;
                const balance = Math.trunc(Number(customerSnap.data().points) || 0);

                if (cost <= 0 || percent <= 0) throw new Error('This reward is no longer available.');
                if (isExpired(promo.expiry_date)) throw new Error('This reward has expired.');
                if (!meets(minSpend)) throw new Error(shortfall(minSpend));
                if (balance < cost) throw new Error(`Not enough points. You need ${cost} but have ${balance}.`);

                // Take the points and create the voucher together.
                tx.update(customerRef, { points: balance - cost });
                const redemption = {
                    customerId: uid,
                    promoId: reward.id,
                    rewardName: title(percent),
                    costPoints: cost,
                    discountPercentage: percent,
                    code,
                    status: 'active',
                    redeemedAt: firebase.firestore.FieldValue.serverTimestamp()
                };
                if (typeof promo.expiry_date === 'string') redemption.validUntil = promo.expiry_date;
                tx.set(db.collection('redemptions').doc(code), redemption);

                return { code, percent, minSpend };
            });

            selected = voucher;
            busyId = null;
            close();
            refresh();
        } catch (error) {
            console.error('Redeem failed:', error);
            busyId = null;
            loadError = error.message;
            renderList();
        }
    }

    // ---------- Live data ----------
    function listen() {
        db.collection('customers').doc(uid).onSnapshot(
            snap => { points = Math.trunc(Number(snap.data()?.points) || 0); renderList(); },
            error => console.error('Could not load points:', error));

        db.collection('promos').where('points_cost', '>', 0).onSnapshot(snap => {
            rewards = snap.docs.map(doc => {
                const p = doc.data();
                return {
                    id: doc.id,
                    cost: Math.trunc(Number(p.points_cost) || 0),
                    percent: Math.trunc(Number(p.discount_percentage) || 0),
                    minSpend: Number(p.required_spend) || 0,
                    expiry: typeof p.expiry_date === 'string' ? p.expiry_date : ''
                };
            }).filter(r => r.cost > 0 && r.percent > 0 && !isExpired(r.expiry))
              .sort((a, b) => a.cost - b.cost);
            renderList();
        }, error => {
            console.error('Could not load rewards:', error);
            loadError = 'Could not load rewards. Please refresh the page.';
            renderList();
        });

        db.collection('redemptions')
            .where('customerId', '==', uid)
            .where('status', '==', 'active')
            .onSnapshot(async snap => {
                const usable = snap.docs.filter(doc => {
                    const percent = Number(doc.data().discountPercentage) || 0;
                    return percent > 0 && percent <= 100 && !isExpired(doc.data().validUntil);
                });
                owned = (await Promise.all(usable.map(async doc => {
                    const data = doc.data();
                    let minSpend = 0;
                    try {
                        const promo = await db.collection('promos').doc(data.promoId).get();
                        minSpend = Number(promo.data()?.required_spend) || 0;
                    } catch (_) { /* the server still checks it */ }
                    return { code: doc.id, percent: Math.trunc(Number(data.discountPercentage)), minSpend };
                }))).sort((a, b) => b.percent - a.percent);

                // Drop a choice that was used or removed meanwhile.
                if (selected && !owned.some(v => v.code === selected.code)) selected = null;
                refresh();
            }, error => console.error('Could not load vouchers:', error));
    }

    // ---------- What the checkout page calls ----------
    return {
        async init(options) {
            db = options.db;
            onChange = options.onChange || onChange;
            blockedReason = options.blockedReason || blockedReason;
            toast = options.toast || toast;

            buildModal();
            document.getElementById('rewardPickBtn')?.addEventListener('click', open);

            const user = await options.ready;
            if (!user) return;
            uid = user.uid;
            listen();
        },

        /** Give it the cart's items total; get back the peso discount. */
        update(itemsSubtotal) {
            subtotal = Number(itemsSubtotal) || 0;
            renderPickBox();
            renderList();
            return selected && subtotal > 0 && meets(selected.minSpend) ? discountOf(selected.percent) : 0;
        },

        /** The code to send with the order, or null. */
        code() {
            return selected && meets(selected.minSpend) ? selected.code : null;
        },

        percent() {
            return selected ? selected.percent : 0;
        },

        clear() {
            selected = null;
            refresh();
        }
    };
})();
