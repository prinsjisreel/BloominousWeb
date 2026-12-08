/**
 * BLOOMINOUS - Void Guard (employee cancellation anti-fraud, WEB side)
 *
 * The same four stages the mobile app uses (lib/void_guard_service.dart), so an
 * employee is treated identically on both:
 *
 *   Stage 1  NORMAL    fewer voids than the "Elevated Void Count"  -> nothing extra
 *   Stage 2  MEDIUM    reaches the Elevated Void Count             -> flagged in Sales
 *                                                                     Anomalies + admin notified
 *   Stage 3  CRITICAL  reaches the Severe Void Count               -> flagged; from then on every
 *                                                                     further cancel needs an
 *                                                                     admin to approve it
 *   Stage 4  REVIEW    critical on 3 different days in 30 days     -> a "Repeated Void Review" is
 *                                                                     opened for the super admin,
 *                                                                     who may pause the employee's
 *                                                                     cancel permission (7 days)
 *
 * The numbers come from the SAME settings the super admin already edits in
 * Sales Anomalies -> "Voids & Refunds":
 *     voidWindowHours   (Void Review Window)
 *     voidCountMedium   (Elevated Void Count)
 *     voidCountCritical (Severe Void Count)
 *
 * DATA CONTRACT (shared with the app - do not rename):
 *   voidRefunds/{orderId}   one record per employee cancellation. The document id IS the
 *                           order id, so an order can only be voided once, and the
 *                           Firestore rules REQUIRE this record to exist in the same write
 *                           as an employee's cancellation. That is what makes the count
 *                           impossible to dodge.
 *       initiatedByEmail, initiatedByUid, initiatedByName, orderId, reason, amount,
 *       branchId, platform, approvedByEmail (null unless an admin approved), timestamp
 *   salesAnomalies          void_spike (medium / critical) and void_review entries
 *   employees/{uid}.cancelPausedUntil   set by the super admin to pause cancelling
 *   notifications           bell notifications for admins
 *
 *   voidApprovals/{orderId} Stage 3 remote approval. The employee's cancel creates a request
 *                           (status 'pending'); ANY admin approves or denies it from Sales
 *                           Anomalies on their own phone / computer. Nobody types a password
 *                           on the employee's device, and if no admin answers the order simply
 *                           stays open (pending) until one does.
 *       orderId, branchId, requestedByEmail/Uid/Name, reason, amount, customerName, platform,
 *       status ('pending' | 'approved' | 'denied'), requestedAt,
 *       decidedByEmail/Uid/Name, decidedAt
 */
window.VoidGuard = (function () {
    'use strict';

    // Stage 4 constants. (Stages 2 and 3 use the super admin's settings.)
    const REVIEW_DAYS = 30;            // look-back for stage 4
    const REVIEW_CRITICAL_DAYS = 3;    // different days of critical voids that open a review
    const PAUSE_DAYS = 7;              // how long a super-admin pause lasts
    const MANILA_OFFSET_MS = 8 * 3600 * 1000; // the shop works in Asia/Manila (UTC+8, no DST)

    const DEFAULTS = { voidWindowHours: 24, voidCountMedium: 2, voidCountCritical: 4 };

    /* ------------------------------------------------------------------ *
     * small helpers
     * ------------------------------------------------------------------ */

    function isEmployee() {
        const role = String(window.currentUserRole || '').toLowerCase();
        return role !== 'admin' && role !== 'super-admin';
    }

    function dayKey(date) {
        const m = new Date(date.getTime() + MANILA_OFFSET_MS);
        return m.getUTCFullYear() + '-' + String(m.getUTCMonth() + 1).padStart(2, '0') + '-' + String(m.getUTCDate()).padStart(2, '0');
    }

    function serverTime() { return firebase.firestore.FieldValue.serverTimestamp(); }

    function who() {
        const user = firebase.auth().currentUser;
        const email = String((user && user.email) || window.currentUserEmail || '').toLowerCase();
        return {
            uid: user ? user.uid : null,
            email: email,
            name: window.currentUserName || email.split('@')[0] || 'Staff',
            branchId: window.currentBranch || null
        };
    }

    /** The three numbers from Sales Anomalies settings (with safe fallbacks). */
    async function getConfig() {
        let raw = {};
        try {
            if (window.SalesAnomalies && typeof window.SalesAnomalies.getConfig === 'function') {
                raw = await window.SalesAnomalies.getConfig();
            } else {
                const doc = await db.collection('settings').doc('anomaly_config').get();
                raw = doc.exists ? doc.data() : {};
            }
        } catch (e) { raw = {}; }
        const num = (v, d) => (typeof v === 'number' && isFinite(v) && v > 0) ? v : d;
        return {
            windowHours: num(raw.voidWindowHours, DEFAULTS.voidWindowHours),
            medium: num(raw.voidCountMedium, DEFAULTS.voidCountMedium),
            critical: num(raw.voidCountCritical, DEFAULTS.voidCountCritical)
        };
    }

    /** Every void this email has made: [{ time: Date, uid, branchId, name }]. */
    async function fetchVoids(email) {
        // ONE equality filter only (no orderBy / range), so no manual Firestore index is needed.
        const snap = await db.collection('voidRefunds').where('initiatedByEmail', '==', email).get();
        const out = [];
        snap.forEach(d => {
            const x = d.data();
            const t = x.timestamp && x.timestamp.toDate ? x.timestamp.toDate() : null;
            if (t) out.push({ time: t, uid: x.initiatedByUid || null, branchId: x.branchId || null, name: x.initiatedByName || null });
        });
        return out;
    }

    function countInWindow(voids, windowHours, nowMs) {
        const since = (nowMs || Date.now()) - windowHours * 3600 * 1000;
        return voids.filter(v => v.time.getTime() >= since).length;
    }

    /**
     * The days (Manila dates) on which this employee reached the Severe Void Count
     * inside a rolling window. Worked out from the void records themselves, so it
     * does not depend on any flag an employee's browser wrote.
     * `afterMs` ignores anything before a decision the super admin already made.
     */
    function criticalDays(voids, cfg, afterMs) {
        const windowMs = cfg.windowHours * 3600 * 1000;
        const sinceMs = Math.max(Date.now() - REVIEW_DAYS * 86400000, afterMs || 0);
        const times = voids.map(v => v.time.getTime()).sort((a, b) => a - b);
        const days = new Set();
        for (let i = 0; i < times.length; i++) {
            if (times[i] < sinceMs) continue;
            let count = 0;
            for (let j = 0; j <= i; j++) { if (times[j] >= times[i] - windowMs) count++; }
            if (count >= cfg.critical) days.add(dayKey(new Date(times[i])));
        }
        return days;
    }

    async function notifyAdmins(title, message, branchId) {
        try {
            await db.collection('notifications').add({
                title: title, message: message, type: 'warning',
                branchId: branchId || window.currentBranch || null,
                created_at: serverTime(), read: false
            });
        } catch (e) { console.warn('VoidGuard: notification failed', e); }
    }

    /* ------------------------------------------------------------------ *
     * BEFORE the cancel: is the employee paused? is approval needed?
     * ------------------------------------------------------------------ */

    async function precheck() {
        const me = who();
        if (!me.uid || !me.email) throw new Error('Please sign in again before cancelling an order.');
        const cfg = await getConfig();

        let pausedUntil = null;
        try {
            const emp = await db.collection('employees').doc(me.uid).get();
            const p = emp.exists ? emp.data().cancelPausedUntil : null;
            if (p && p.toDate && p.toDate().getTime() > Date.now()) pausedUntil = p.toDate();
        } catch (e) { /* the Firestore rules still enforce a pause */ }

        const voids = await fetchVoids(me.email);
        const priorCount = countInWindow(voids, cfg.windowHours);
        return Object.assign({}, me, {
            cfg: cfg,
            priorCount: priorCount,
            pausedUntil: pausedUntil,
            paused: !!pausedUntil,
            needsApproval: priorCount >= cfg.critical
        });
    }

    /* ------------------------------------------------------------------ *
     * Stage 3: REMOTE APPROVAL (replaces typing an admin password)
     * ------------------------------------------------------------------ */

    function approvalRef(orderId) { return db.collection('voidApprovals').doc(orderId); }

    /**
     * Makes sure a request exists for this order and returns its current data.
     *   - nothing yet        -> creates a pending request and notifies the admins
     *   - pending / approved -> reuses it (so re-opening the cancel never spams the admins)
     *   - denied             -> the employee may ask again: the same document goes back to pending
     */
    async function ensureRequest(pre, info) {
        const ref = approvalRef(info.orderId);
        const snap = await ref.get();
        const old = snap.exists ? snap.data() : null;
        if (old && (old.status === 'pending' || old.status === 'approved')) return old;

        const data = {
            orderId: info.orderId,
            branchId: pre.branchId || null,
            requestedByEmail: pre.email,
            requestedByUid: pre.uid,
            requestedByName: pre.name,
            reason: info.reason || null,
            amount: typeof info.amount === 'number' ? info.amount : 0,
            customerName: info.customerName || null,
            platform: 'web',
            status: 'pending',
            requestedAt: serverTime()
        };
        await ref.set(data);   // create (first time) or update (after a denial); the rules decide which is allowed

        await notifyAdmins('Cancellation approval needed',
            pre.name + ' (' + pre.email + ') wants to cancel order #' + String(info.orderId).slice(-6).toUpperCase() +
            (info.customerName ? ' for ' + info.customerName : '') + ' (₱' + (data.amount).toFixed(2) + ')' +
            (info.reason ? '. Reason: ' + info.reason : '') + '. Open Sales Anomalies to approve or deny.', pre.branchId);
        return data;
    }

    /* ------------------------------------------------------------------ *
     * admin side: the pending list + Approve / Deny
     * ------------------------------------------------------------------ */

    /** Live list of pending requests. cb receives [{id, ...data}], newest first. Returns the unsubscribe function. */
    function listenPendingApprovals(cb) {
        return db.collection('voidApprovals').where('status', '==', 'pending').onSnapshot(snap => {
            const rows = [];
            snap.forEach(d => rows.push(Object.assign({ id: d.id }, d.data())));
            rows.sort((x, y) => {
                const a = x.requestedAt && x.requestedAt.toMillis ? x.requestedAt.toMillis() : 0;
                const b = y.requestedAt && y.requestedAt.toMillis ? y.requestedAt.toMillis() : 0;
                return b - a;
            });
            cb(rows);
        }, err => console.warn('VoidGuard: approval list failed', err));
    }

    /** decision: 'approved' | 'denied'. Only an admin / super admin can do this (the rules check it). */
    async function decideApproval(orderId, decision) {
        const me = firebase.auth().currentUser;
        if (!me) throw new Error('Please sign in again.');
        const email = String(me.email || '').toLowerCase();
        const ref = approvalRef(orderId);
        const snap = await ref.get();
        if (!snap.exists || snap.data().status !== 'pending') throw new Error('This request was already answered.');
        const req = snap.data();
        if (String(req.requestedByEmail || '').toLowerCase() === email) throw new Error('You cannot approve your own cancellation.');

        await ref.update({
            status: decision,
            decidedByEmail: email,
            decidedByUid: me.uid,
            decidedByName: window.currentUserName || email.split('@')[0],
            decidedAt: serverTime()
        });
        try {
            await db.collection('admin_actions').add({
                actorUid: me.uid, actorEmail: email, actorRole: window.currentUserRole || null,
                action: decision === 'approved' ? 'void_cancel_approved' : 'void_cancel_denied',
                targetEmail: req.requestedByEmail || null,
                details: (decision === 'approved' ? 'Approved' : 'Denied') + ' cancellation of order #' +
                    String(orderId).slice(-6).toUpperCase() + ' requested by ' + req.requestedByEmail + '.',
                timestamp: serverTime()
            });
        } catch (e) { console.warn('VoidGuard: audit log failed', e); }
    }

    /* ------------------------------------------------------------------ *
     * the void record (written in the SAME transaction as the cancel)
     * ------------------------------------------------------------------ */

    function recordRef(orderId) { return db.collection('voidRefunds').doc(orderId); }

    function recordData(pre, info) {
        return {
            initiatedByEmail: pre.email,
            initiatedByUid: pre.uid,
            initiatedByName: pre.name,
            orderId: info.orderId,
            reason: info.reason || null,
            amount: typeof info.amount === 'number' ? info.amount : 0,
            branchId: pre.branchId,
            platform: 'web',
            approvedByEmail: info.approvedByEmail || null,
            timestamp: serverTime()
        };
    }

    /* ------------------------------------------------------------------ *
     * AFTER the cancel: stage 2 / 3 flags, notifications, stage 4 review
     * ------------------------------------------------------------------ */

    async function afterCancel(pre, info) {
        const n = pre.priorCount + 1;                 // this cancel is the n-th in the window
        const cfg = pre.cfg;
        const level = n >= cfg.critical ? 'critical' : (n >= cfg.medium ? 'medium' : null);
        const outcome = { level: level, count: n, reviewOpened: false };
        if (!level) return outcome;

        const limit = level === 'critical' ? cfg.critical : cfg.medium;
        const detail = n + ' voids/cancellations initiated by this account in the last ' + cfg.windowHours + 'h (' +
            (level === 'critical' ? 'critical' : 'review') + ' limit: ' + limit + ').' +
            (info.approvedByEmail ? ' Approved by ' + info.approvedByEmail + '.' : '');

        try {
            await db.collection('salesAnomalies').add({
                type: 'void_spike',
                severity: level,
                detail: detail,
                branchId: pre.branchId,
                cashierEmail: pre.email,
                cashierName: pre.name,
                employeeUid: pre.uid,
                orderId: info.orderId,
                invoiceId: null,
                justificationNote: info.reasonLabel || null,
                overriddenBy: info.approvedByEmail || null,
                status: info.approvedByEmail ? 'overridden' : 'logged',
                voidCount: n,
                timestamp: serverTime()
            });
        } catch (e) { console.warn('VoidGuard: could not log the anomaly', e); }

        // Tell the admins when the level is first reached, and whenever an approval was used.
        if (n === cfg.medium || n === cfg.critical || info.approvedByEmail) {
            await notifyAdmins(
                level === 'critical' ? 'Critical void count: ' + pre.name : 'Elevated void count: ' + pre.name,
                pre.name + ' (' + pre.email + ') has cancelled ' + n + ' order(s) in ' + cfg.windowHours + 'h.' +
                    (level === 'critical' ? ' Further cancels now need admin approval.' : ''),
                pre.branchId);
        }

        if (level === 'critical') {
            try {
                const voids = await fetchVoids(pre.email);
                outcome.reviewOpened = await ensureReview({ email: pre.email, uid: pre.uid, name: pre.name, branchId: pre.branchId }, voids, cfg);
            } catch (e) { console.warn('VoidGuard: review check failed', e); }
        }
        return outcome;
    }

    /**
     * Stage 4. Opens ONE "void_review" for the super admin when the employee reached the
     * Severe Void Count on REVIEW_CRITICAL_DAYS different days in the last REVIEW_DAYS days.
     * After the super admin decides, only critical days AFTER that decision count again.
     */
    async function ensureReview(emp, voids, cfg) {
        const snap = await db.collection('salesAnomalies').where('cashierEmail', '==', emp.email).get();
        let lastDecisionMs = 0;
        let open = false;
        snap.forEach(d => {
            const x = d.data();
            if (x.type !== 'void_review') return;
            if (x.status === 'pending_review') open = true;
            if (x.status === 'paused' && x.pausedUntil && x.pausedUntil.toDate && x.pausedUntil.toDate().getTime() > Date.now()) open = true;
            const dec = x.decidedAt && x.decidedAt.toDate ? x.decidedAt.toDate().getTime() : 0;
            if (dec > lastDecisionMs) lastDecisionMs = dec;
        });
        if (open) return false;

        const days = criticalDays(voids, cfg, lastDecisionMs);
        if (days.size < REVIEW_CRITICAL_DAYS) return false;

        const list = Array.from(days).sort();
        await db.collection('salesAnomalies').add({
            type: 'void_review',
            severity: 'critical',
            detail: 'Repeated critical voids: the severe count (' + cfg.critical + ' in ' + cfg.windowHours + 'h) was reached on ' +
                days.size + ' different days in the last ' + REVIEW_DAYS + ' days (' + list.join(', ') + '). Super admin review needed.',
            branchId: emp.branchId || null,
            cashierEmail: emp.email,
            cashierName: emp.name || null,
            employeeUid: emp.uid || null,
            criticalDays: list,
            status: 'pending_review',
            timestamp: serverTime()
        });
        await notifyAdmins('Repeated void review: ' + (emp.name || emp.email),
            (emp.name || emp.email) + ' reached the critical void count on ' + days.size + ' different days in ' + REVIEW_DAYS +
            ' days. Open Sales Anomalies to review.', emp.branchId);
        return true;
    }

    /**
     * Backstop for the admin side: every time an admin opens Sales Anomalies, look at all voids
     * of the last 30 days and open any review that is due. It reads the mandatory void
     * records, so it works even if an employee's own browser never opened the review.
     */
    async function sweep() {
        const cfg = await getConfig();
        const since = firebase.firestore.Timestamp.fromDate(new Date(Date.now() - REVIEW_DAYS * 86400000));
        const snap = await db.collection('voidRefunds').where('timestamp', '>=', since).get();
        const byEmail = {};
        snap.forEach(d => {
            const x = d.data();
            const email = String(x.initiatedByEmail || '').toLowerCase();
            const t = x.timestamp && x.timestamp.toDate ? x.timestamp.toDate() : null;
            if (!email || !t) return;
            (byEmail[email] = byEmail[email] || []).push({ time: t, uid: x.initiatedByUid || null, branchId: x.branchId || null, name: x.initiatedByName || null });
        });
        for (const email of Object.keys(byEmail)) {
            const voids = byEmail[email];
            const first = voids[0];
            try {
                await ensureReview({ email: email, uid: first.uid, name: first.name, branchId: first.branchId }, voids, cfg);
            } catch (e) { console.warn('VoidGuard sweep failed for ' + email, e); }
        }
    }

    /* ------------------------------------------------------------------ *
     * super admin decisions on a void_review card
     * ------------------------------------------------------------------ */

    /** decision: 'pause' | 'dismiss' | 'lift' */
    async function decide(anomaly, decision) {
        const me = firebase.auth().currentUser;
        const ref = db.collection('salesAnomalies').doc(anomaly.id);
        const base = { decidedBy: (me && me.email) || window.currentUserEmail || null, decidedAt: serverTime() };
        let action = '';
        let details = '';

        if (decision === 'pause') {
            if (!anomaly.employeeUid) throw new Error('This review has no employee id, so the pause cannot be applied.');
            const until = new Date(Date.now() + PAUSE_DAYS * 86400000);
            await db.collection('employees').doc(anomaly.employeeUid).update({
                cancelPausedUntil: firebase.firestore.Timestamp.fromDate(until),
                cancelPauseReason: 'Repeated critical void counts',
                cancelPausedBy: base.decidedBy
            });
            await ref.update(Object.assign({ status: 'paused', pausedUntil: firebase.firestore.Timestamp.fromDate(until) }, base));
            action = 'void_cancel_paused';
            details = 'Cancel permission paused for ' + PAUSE_DAYS + ' days for ' + anomaly.cashierEmail + ' (repeated critical voids).';
        } else if (decision === 'lift') {
            if (anomaly.employeeUid) {
                await db.collection('employees').doc(anomaly.employeeUid).update({
                    cancelPausedUntil: firebase.firestore.FieldValue.delete(),
                    cancelPauseReason: firebase.firestore.FieldValue.delete(),
                    cancelPausedBy: firebase.firestore.FieldValue.delete()
                });
            }
            await ref.update(Object.assign({ status: 'lifted' }, base));
            action = 'void_cancel_pause_lifted';
            details = 'Cancel pause lifted for ' + anomaly.cashierEmail + '.';
        } else {
            await ref.update(Object.assign({ status: 'dismissed' }, base));
            action = 'void_review_dismissed';
            details = 'Repeated void review dismissed for ' + anomaly.cashierEmail + '.';
        }

        try {
            await db.collection('admin_actions').add({
                actorUid: me ? me.uid : null,
                actorEmail: base.decidedBy,
                actorRole: window.currentUserRole || null,
                action: action,
                targetUid: anomaly.employeeUid || null,
                targetEmail: anomaly.cashierEmail || null,
                details: details,
                timestamp: serverTime()
            });
        } catch (e) { console.warn('VoidGuard: audit log failed', e); }
    }

    /* ------------------------------------------------------------------ *
     * small dialogs (plain DOM so they work on any page)
     * ------------------------------------------------------------------ */

    function overlay() {
        const o = document.createElement('div');
        o.style.cssText = 'position:fixed;inset:0;background:rgba(0,0,0,.55);z-index:99999;display:flex;align-items:center;justify-content:center;padding:16px;';
        return o;
    }
    function box() {
        const b = document.createElement('div');
        b.style.cssText = 'background:var(--surface,#fff);color:var(--text-main,#363949);border-radius:24px;padding:26px;max-width:420px;width:100%;box-shadow:0 20px 60px rgba(0,0,0,.3);font-family:inherit;';
        return b;
    }
    function el(tag, css, text) {
        const n = document.createElement(tag);
        if (css) n.style.cssText = css;
        if (text !== undefined) n.textContent = text;
        return n;
    }
    function field(type, placeholder) {
        const i = document.createElement('input');
        i.type = type; i.placeholder = placeholder; i.autocomplete = 'off';
        i.style.cssText = 'width:100%;padding:12px 14px;border:1px solid #d1d5db;border-radius:12px;margin-top:10px;font-size:14px;box-sizing:border-box;background:var(--surface,#fff);color:var(--text-main,#363949);';
        return i;
    }
    function button(label, primary) {
        const b = el('button', 'border:none;border-radius:999px;padding:11px 20px;font-weight:800;font-size:13px;cursor:pointer;' +
            (primary ? 'background:#dc2626;color:#fff;' : 'background:#f3f4f6;color:#374151;'), label);
        b.type = 'button';
        return b;
    }

    /**
     * Stage 3 dialog: sends the request, then WAITS (live) for an admin on their own device.
     * Resolves with the approving admin's email, or null when it was denied or the employee
     * chose "Keep order". "Keep order" does NOT withdraw the request: it stays pending and
     * the order stays open, so a later tap on Cancel picks the answer up.
     * info = { orderId, reason, amount, customerName }
     */
    async function askApproval(pre, info) {
        const req = await ensureRequest(pre, info);
        if (req.status === 'approved' && req.decidedByEmail) return req.decidedByEmail;

        return new Promise(resolve => {
            const o = overlay(); const b = box();
            b.appendChild(el('h3', 'margin:0 0 8px;font-size:18px;font-weight:900;', 'Waiting for admin approval'));
            b.appendChild(el('p', 'margin:0;font-size:13px;line-height:1.5;color:#6b7280;',
                'You have already cancelled ' + pre.priorCount + ' order(s) in the last ' + pre.cfg.windowHours +
                ' hours (severe limit: ' + pre.cfg.critical + '). Your request was sent to the admins. ' +
                'This screen updates by itself as soon as an admin answers.'));
            const status = el('p', 'margin:14px 0 0;font-size:13px;font-weight:800;color:#b45309;', 'Pending... the order stays open until an admin decides.');
            const row = el('div', 'display:flex;gap:8px;justify-content:flex-end;margin-top:14px;');
            const later = button('Keep order & check later', false);
            row.appendChild(later);
            [status, row].forEach(n => b.appendChild(n));
            o.appendChild(b); document.body.appendChild(o);

            let unsub = null;
            const finish = v => { if (unsub) unsub(); o.remove(); resolve(v); };
            later.addEventListener('click', () => finish(null));

            unsub = approvalRef(info.orderId).onSnapshot(snap => {
                const d = snap.exists ? snap.data() : null;
                if (!d) return;
                if (d.status === 'approved' && d.decidedByEmail) {
                    status.style.color = '#16a34a';
                    status.textContent = 'Approved by ' + d.decidedByEmail + '. Cancelling...';
                    setTimeout(() => finish(d.decidedByEmail), 600);
                } else if (d.status === 'denied') {
                    status.style.color = '#dc2626';
                    status.textContent = 'An admin denied this cancellation' + (d.decidedByEmail ? ' (' + d.decidedByEmail + ')' : '') + '. The order stays open.';
                    later.textContent = 'Close';
                    // stop listening, but leave the message up until the employee closes it
                    if (unsub) { unsub(); unsub = null; }
                    later.onclick = null;
                    later.addEventListener('click', () => finish(null), { once: true });
                }
            }, err => { status.style.color = '#dc2626'; status.textContent = 'Could not follow the request: ' + err.message; });
        });
    }

    /** Stage 4 pause dialog with an optional explanation to the super admin. */
    function showPaused(pre) {
        return new Promise(resolve => {
            const o = overlay(); const b = box();
            b.appendChild(el('h3', 'margin:0 0 8px;font-size:18px;font-weight:900;', 'Cancelling is paused for your account'));
            b.appendChild(el('p', 'margin:0;font-size:13px;line-height:1.5;color:#6b7280;',
                'The super admin paused order cancellation for your account until ' + pre.pausedUntil.toLocaleString() +
                ' after repeated critical void counts. You can still take and prepare orders. ' +
                'If you think this is a mistake, write your side below and it will be sent to the super admin.'));
            const note = document.createElement('textarea');
            note.rows = 3; note.maxLength = 500; note.placeholder = 'Your explanation (optional)';
            note.style.cssText = 'width:100%;padding:12px 14px;border:1px solid #d1d5db;border-radius:12px;margin-top:12px;font-size:14px;box-sizing:border-box;background:var(--surface,#fff);color:var(--text-main,#363949);';
            const msg = el('p', 'margin:8px 0 0;font-size:12px;font-weight:700;color:#16a34a;min-height:16px;', '');
            const row = el('div', 'display:flex;gap:8px;justify-content:flex-end;margin-top:14px;');
            const close = button('Close', false);
            const send = button('Send explanation', true);
            send.style.background = '#7B79F2';
            row.appendChild(close); row.appendChild(send);
            [note, msg, row].forEach(n => b.appendChild(n));
            o.appendChild(b); document.body.appendChild(o);

            close.addEventListener('click', () => { o.remove(); resolve(); });
            send.addEventListener('click', async () => {
                const text = note.value.trim();
                if (text.length < 5) { msg.style.color = '#dc2626'; msg.textContent = 'Please write a few words first.'; return; }
                send.disabled = true;
                await notifyAdmins('Void review: explanation from ' + pre.name,
                    pre.name + ' (' + pre.email + '): ' + text, pre.branchId);
                msg.style.color = '#16a34a'; msg.textContent = 'Sent to the super admin.';
            });
        });
    }

    /** Small non-blocking message at the bottom of the screen. */
    function notice(text) {
        const t = el('div', 'position:fixed;left:50%;bottom:24px;transform:translateX(-50%);background:#111827;color:#fff;padding:14px 20px;border-radius:14px;font-size:13px;font-weight:700;z-index:99999;max-width:90vw;box-shadow:0 10px 30px rgba(0,0,0,.3);', text);
        document.body.appendChild(t);
        setTimeout(() => t.remove(), 7000);
    }

    return {
        isEmployee: isEmployee,
        precheck: precheck,
        askApproval: askApproval,
        listenPendingApprovals: listenPendingApprovals,
        decideApproval: decideApproval,
        showPaused: showPaused,
        recordRef: recordRef,
        recordData: recordData,
        afterCancel: afterCancel,
        sweep: sweep,
        decide: decide,
        notice: notice
    };
})();
