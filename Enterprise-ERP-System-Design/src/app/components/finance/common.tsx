import { NavLink } from "react-router";
import { useI18n } from "../../context/I18nContext";
import { useAccess } from "../../access";
import { useState as useStateF } from "react";
import { toast as toastF } from "sonner";
import { Button as ButtonF } from "../ui/button";
import { Input as InputF } from "../ui/input";
import { Dialog as DialogF, DialogContent as DialogContentF, DialogFooter as DialogFooterF, DialogHeader as DialogHeaderF, DialogTitle as DialogTitleF } from "../ui/dialog";
import { useApi as useApiF, post as postF } from "../../hooks/useApi";
import { API_BASE, tokenStorage } from "../../services/api";
import { Field as FieldF, selectClass as selectClassF, nm as nmF } from "../inventory/common";

const TABS: [string, string, string, boolean][] = [
  ["/accounting", "Overview", "نظرة عامة", true],
  ["/accounting/invoices", "Supplier invoices", "فواتير الموردين", false],
  ["/accounting/payments", "Supplier payments", "مدفوعات الموردين", false],
  ["/accounting/receipts", "Customer receipts", "تحصيلات العملاء", false],
  ["/accounting/credit-notes", "Credit notes", "الإشعارات الدائنة", false],
  ["/accounting/treasury", "Banks & cash", "البنوك والنقدية", false],
  ["/accounting/reconciliation", "Bank reconciliation", "مطابقة البنك", false],
  ["/accounting/petty-cash", "Petty cash", "العهدة النثرية", false],
  ["/accounting/adjustments", "Refunds & adjustments", "المردودات والتسويات", false],
  ["/accounting/followups", "Customer follow-up", "متابعة العملاء", false],
  ["/accounting/payroll", "Payroll", "الرواتب", false],
  ["/accounting/assets", "Fixed assets", "الأصول الثابتة", false],
  ["/accounting/ledger", "Journal & accounts", "القيود والحسابات", false],
  ["/accounting/account-ledger", "Account ledger", "دفتر الأستاذ", false],
  ["/accounting/recurring", "Recurring entries", "القيود المتكررة", false],
  ["/accounting/budgets", "Budgets", "الموازنات", false],
  ["/accounting/statements", "Statements", "القوائم المالية", false],
  ["/accounting/reports", "Reports", "التقارير", false],
  ["/accounting/closing", "Closing & VAT", "الإقفال والضريبة", false],
  ["/accounting/opening", "Opening balances", "الأرصدة الافتتاحية", false],
];

export function FinanceNav() {
  const { isRTL } = useI18n();
  const { canOpen } = useAccess();
  return (
    <nav className="flex gap-1 overflow-x-auto border-b pb-3" aria-label="finance">
      {TABS.filter(([to]) => canOpen(to)).map(([to, en, ar, end]) => (
        <NavLink
          key={to}
          to={to}
          end={end}
          className={({ isActive }) =>
            `px-3 py-1.5 rounded-md text-sm whitespace-nowrap ${isActive ? "bg-primary text-primary-foreground font-semibold" : "text-muted-foreground hover:bg-muted"}`
          }
        >
          {isRTL ? ar : en}
        </NavLink>
      ))}
    </nav>
  );
}

export interface Invoice {
  id: number; number: string; supplier_invoice_no: string; invoice_date: string; due_date: string; status: string; match_status: string | null;
  subtotal: number; vat_amount: number; total: number; paid_amount: number; supplier_name: string; supplier_id: number; po_number: string; purchase_order_id: number;
  open_amount: number; overdue: boolean;
}
export interface InvoiceLine {
  id: number; item_id: number; item_name: string; item_name_ar: string | null; qty_kg: number; price: number; amount: number;
  po_price: number | null; received_kg: number | null; billable_kg: number | null; issue: string | null;
}
export interface InvoiceDetailData extends Invoice {
  vat_rate_pct: number; match_note: string | null; decision_note: string | null; reject_reason_code: string | null; entry_number: string | null;
  created_by: number; notes: string | null; overdue_days: number; lines: InvoiceLine[];
}
export interface Reason { code: string; gate: string; name_en: string; name_ar: string | null }

/** reject reasons of the finance gate (finance first, then the general ones), one per code */
export function financeReasons(all: Reason[] | null): Reason[] {
  const m = new Map<string, Reason>();
  [...(all ?? [])].sort((a) => (a.gate === "finance" ? -1 : 1)).forEach((r) => { if ((r.gate === "finance" || r.gate === "general") && !m.has(r.code)) m.set(r.code, r); });
  return [...m.values()];
}

// ─── shared by the treasury / closing / payroll / assets pages ───────────────────────────────

export interface TreasuryAccount { id: number; gl_account_id: number; code: string; kind: "bank" | "cash" | "petty"; name: string; bank_name: string | null; iban: string | null; custodian_user_id: number | null; float_limit: number; is_active: boolean; balance: number; unmatched_lines: number }
export interface GlAccount { id: number; code: string; name_en: string; name_ar: string | null; type: string; system_key: string | null; is_postable: number | string; is_active: number | string }
export const num = (v: number | null | undefined) => Number(v ?? 0).toLocaleString("en-US", { minimumFractionDigits: 2, maximumFractionDigits: 2 });
export const today = () => new Date().toLocaleDateString("sv");

/** approve / reject buttons for a document waiting for a second person; reject asks for a reason from the list */
export function DecideButtons({ path, isRTL, onDone, approveLabel }: { path: string; isRTL: boolean; onDone: () => void; approveLabel?: string }) {
  const reasons = financeReasons(useApiF<Reason[]>("/reject-reasons").data);
  const [rej, setRej] = useStateF<{ code: string; note: string } | null>(null);
  const send = async (body: object, ok: string) => {
    try { await postF(path, body); toastF.success(ok); onDone(); } catch (e: any) { toastF.error(e.message); }
  };
  return (
    <>
      <ButtonF size="sm" onClick={() => send({ action: "approve" }, isRTL ? "تم الاعتماد" : "Approved")}>{approveLabel ?? (isRTL ? "اعتماد" : "Approve")}</ButtonF>{" "}
      <ButtonF size="sm" variant="outline" onClick={() => setRej({ code: reasons[0]?.code ?? "", note: "" })}>{isRTL ? "رفض" : "Reject"}</ButtonF>
      <DialogF open={!!rej} onOpenChange={(o) => !o && setRej(null)}>
        <DialogContentF>
          <form className="space-y-4" onSubmit={(e) => { e.preventDefault(); send({ action: "reject", reason_code: rej!.code, note: rej!.note || undefined }, isRTL ? "تم الرفض" : "Rejected"); setRej(null); }}>
            <DialogHeaderF><DialogTitleF>{isRTL ? "رفض" : "Reject"}</DialogTitleF></DialogHeaderF>
            <FieldF id="dr_code" label={isRTL ? "السبب" : "Reason"}>
              <select id="dr_code" className={selectClassF} required value={rej?.code ?? ""} onChange={(e) => setRej((s) => s && { ...s, code: e.target.value })}>
                {reasons.map((r) => <option key={r.code} value={r.code}>{nmF(isRTL, r.name_en, r.name_ar)}</option>)}
              </select>
            </FieldF>
            <FieldF id="dr_note" label={isRTL ? "ملاحظة" : "Note"}><InputF id="dr_note" value={rej?.note ?? ""} onChange={(e) => setRej((s) => s && { ...s, note: e.target.value })} /></FieldF>
            <DialogFooterF><ButtonF type="submit">{isRTL ? "رفض" : "Reject"}</ButtonF></DialogFooterF>
          </form>
        </DialogContentF>
      </DialogF>
    </>
  );
}

/** download a file the API makes (XML, CSV) with the signed-in person's token */
export async function downloadAuthed(path: string, filename: string) {
  const r = await fetch(`${API_BASE}${path}`, { headers: { Authorization: `Bearer ${tokenStorage.get()}`, ...(tokenStorage.getCompany() ? { "X-Company-Id": String(tokenStorage.getCompany()) } : {}) } });
  if (!r.ok) { toastF.error((await r.json().catch(() => ({})))?.error ?? "Download failed"); return; }
  const a = document.createElement("a"); a.href = URL.createObjectURL(await r.blob()); a.download = filename; a.click();
}

/** a bank statement saved from Excel as CSV: date, description, reference, amount  — or —  date, description, reference, debit (out), credit (in).
 *  Dates as YYYY-MM-DD or DD/MM/YYYY; the header row is skipped. */
export function parseStatementCsv(text: string): { date: string; description: string; reference: string; amount: number }[] {
  const rows = text.replace(/^﻿/, "").split(/\r?\n/).filter((l) => l.trim() !== "");
  const split = (l: string) => { const out: string[] = []; let cur = "", q = false; for (const ch of l) { if (ch === '"') q = !q; else if ((ch === "," || ch === ";") && !q) { out.push(cur.trim()); cur = ""; } else cur += ch; } out.push(cur.trim()); return out; };
  const date = (s: string) => { const m = s.match(/^(\d{1,2})[/.-](\d{1,2})[/.-](\d{4})$/); return m ? `${m[3]}-${m[2].padStart(2, "0")}-${m[1].padStart(2, "0")}` : s; };
  const n = (s: string) => Number((s || "0").replace(/[^\d.-]/g, "")) || 0;
  return rows.map(split).filter((c) => /\d/.test(c[0] ?? "") && !/date|تاريخ/i.test(c[0])).map((c) => ({
    date: date(c[0]), description: c[1] ?? "", reference: c[2] ?? "", amount: c.length >= 5 ? Math.round((n(c[4]) - n(c[3])) * 100) / 100 : n(c[3]),
  })).filter((r) => r.amount !== 0);
}
