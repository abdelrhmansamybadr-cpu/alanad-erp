import { useState } from "react";
import { toast } from "sonner";
import { Card } from "../ui/card";
import { Badge } from "../ui/badge";
import { Button } from "../ui/button";
import { Input } from "../ui/input";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { post } from "../../hooks/useApi";
import { ErrorBox } from "../inventory/common";

/** a photo or PDF picked by the user, as base64 for the API */
export function readFileBase64(f: File): Promise<{ file_base64: string; file_name: string }> {
  return new Promise((res, rej) => { const r = new FileReader(); r.onload = () => res({ file_base64: String(r.result).split(",")[1] ?? "", file_name: f.name }); r.onerror = rej; r.readAsDataURL(f); });
}

interface GateDelivery { id: number; status: string; store_quality?: string | null; store_quality_note?: string | null; return_deal?: string | null; gate_sort_status?: string | null;
  lines?: { item_id: number; item_name: string; received_kg: number; rejected_kg: number }[]; gate_sort?: { item_id: number; item_name: string; good_kg: string; bad_kg: string }[];
  returns?: { id: number; number: string; kg: number; status: string; deal: string | null; due_at: string | null; overdue: boolean; truck_plate: string | null }[] }
const DEAL: Record<string, [string, string]> = { full: ["Full return to the seller", "إرجاع كامل للبائع"], one_day: ["Return within one day", "إرجاع خلال يوم"], keep_good: ["Keep the good, return the bad", "نأخذ الجيد ونرجع السيئ"] };

/** the gate after the old steps: the store's own quality view, the buyer's deal with the seller, preparation's sorting and the store's approval, the returns */
export function GatePanel({ d, reload }: { d: GateDelivery; reload: () => void }) {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const [note, setNote] = useState("");
  const [sort, setSort] = useState<Record<number, { good: string; bad: string }>>({});
  const [error, setError] = useState("");
  const open = !["Stored", "Rejected"].includes(d.status);
  const rejected = (d.lines ?? []).some((l) => Number(l.rejected_kg) > 0);
  const bad = d.store_quality === "bad" || rejected;
  const go = async (path: string, body: object, ok: string) => { setError(""); try { await post(path, body); toast.success(ok); setNote(""); reload(); } catch (e: any) { setError(e.message); } };
  const show = open || (d.returns ?? []).length > 0 || d.store_quality;
  if (!show) return null;

  return (
    <Card className="p-5 space-y-3 border-amber-300">
      <h2 className="font-semibold">{T("Gate: store check and the deal with the seller", "البوابة: فحص المخزن والاتفاق مع البائع")}</h2>
      <ErrorBox message={error} />
      <p className="text-sm">{T("Store's view", "رأي المخزن")}: {d.store_quality ? <Badge className={d.store_quality === "good" ? "bg-emerald-600 hover:bg-emerald-600" : "bg-red-600 hover:bg-red-600"}>{d.store_quality === "good" ? T("good", "جيدة") : T("bad", "سيئة")}</Badge> : T("not given", "لم يُسجَّل")}
        {d.store_quality_note ? ` · ${d.store_quality_note}` : ""}</p>
      {open && can("deliveries", "store") && !d.return_deal && (
        <div className="flex flex-wrap gap-2 items-center">
          <Input className="max-w-sm" placeholder={T("What is wrong (needed for bad)", "ما المشكلة (مطلوب عند السيئ)")} value={note} onChange={(e) => setNote(e.target.value)} />
          <Button size="sm" variant="outline" onClick={() => go(`/deliveries/${d.id}/store-quality`, { result: "good" }, T("Saved", "تم الحفظ"))}>{T("Quality good", "الجودة جيدة")}</Button>
          <Button size="sm" variant="destructive" disabled={!note.trim()} onClick={() => go(`/deliveries/${d.id}/store-quality`, { result: "bad", note }, T("The buyer was told", "أُبلغ المندوب"))}>{T("Quality bad", "الجودة سيئة")}</Button>
        </div>
      )}
      {bad && open && !d.return_deal && can("deliveries", "deal") && (
        <div className="space-y-2">
          <p className="text-sm font-medium">{T("The deal with the seller", "الاتفاق مع البائع")}</p>
          <div className="flex flex-wrap gap-2">{Object.entries(DEAL).map(([k, v]) => <Button key={k} size="sm" variant={k === "keep_good" ? "default" : "outline"} onClick={() => go(`/deliveries/${d.id}/return-deal`, { deal: k, note: note || undefined }, T("Saved", "تم الحفظ"))}>{T(v[0], v[1])}</Button>)}</div>
        </div>
      )}
      {d.return_deal && <p className="text-sm">{T("Deal", "الاتفاق")}: <b>{T(DEAL[d.return_deal][0], DEAL[d.return_deal][1])}</b></p>}
      {d.gate_sort_status === "Waiting" && can("deliveries", "sort") && (
        <div className="space-y-2">
          <p className="text-sm font-medium">{T("Preparation: separate the good from the bad", "التجهيز: افصل الجيد عن السيئ")}</p>
          {(d.lines ?? []).map((l) => (
            <div key={l.item_id} className="flex flex-wrap gap-2 items-center text-sm">
              <span className="w-40">{l.item_name} <span dir="ltr">({l.received_kg} kg)</span></span>
              <Input aria-label={`good ${l.item_name}`} className="w-28" type="number" inputMode="decimal" placeholder={T("good kg", "جيد كجم")} dir="ltr" value={sort[l.item_id]?.good ?? ""} onChange={(e) => setSort((s) => ({ ...s, [l.item_id]: { good: e.target.value, bad: s[l.item_id]?.bad ?? "" } }))} />
              <Input aria-label={`bad ${l.item_name}`} className="w-28" type="number" inputMode="decimal" placeholder={T("bad kg", "سيئ كجم")} dir="ltr" value={sort[l.item_id]?.bad ?? ""} onChange={(e) => setSort((s) => ({ ...s, [l.item_id]: { good: s[l.item_id]?.good ?? "", bad: e.target.value } }))} />
            </div>
          ))}
          <Button size="sm" onClick={() => go(`/deliveries/${d.id}/gate-sort`, { lines: (d.lines ?? []).map((l) => ({ item_id: l.item_id, good_kg: Number(sort[l.item_id]?.good || 0), bad_kg: Number(sort[l.item_id]?.bad || 0) })) }, T("Sent to the store for approval", "أُرسل للمخزن للاعتماد"))}>{T("Save the sorting", "حفظ الفرز")}</Button>
        </div>
      )}
      {d.gate_sort_status && d.gate_sort_status !== "Waiting" && (
        <div className="text-sm space-y-1">
          {(d.gate_sort ?? []).map((g) => <p key={g.item_id}>{g.item_name}: <span dir="ltr">{T("good", "جيد")} {g.good_kg} · {T("bad", "سيئ")} {g.bad_kg} kg</span></p>)}
          {d.gate_sort_status === "Sorted" && can("deliveries", "store") && <span className="flex gap-2">
            <Button size="sm" onClick={() => go(`/deliveries/${d.id}/gate-sort-decide`, { action: "approve" }, T("Approved: the bad part goes back to the seller", "تم الاعتماد: السيئ يُرجع للبائع"))}>{T("Approve the sorting", "اعتماد الفرز")}</Button>
            <Button size="sm" variant="outline" disabled={!note.trim()} onClick={() => go(`/deliveries/${d.id}/gate-sort-decide`, { action: "reject", note }, T("Sent back for sorting", "أُعيد للفرز"))}>{T("Sort again (write why above)", "إعادة الفرز (اكتب السبب أعلاه)")}</Button></span>}
          {d.gate_sort_status === "Approved" && <Badge className="bg-emerald-600 hover:bg-emerald-600">{T("Sorting approved by the store", "الفرز معتمد من المخزن")}</Badge>}
        </div>
      )}
      {(d.returns ?? []).length > 0 && (
        <div className="text-sm space-y-1 border-t pt-2">
          <p className="font-medium">{T("Back to the seller", "مرتجع للبائع")}</p>
          {(d.returns ?? []).map((r) => <p key={r.id}><span className="font-mono">{r.number}</span> · <span dir="ltr">{r.kg} kg</span> · {r.status === "Returned" ? <Badge className="bg-emerald-600 hover:bg-emerald-600">{T("returned", "تم الإرجاع")} {r.truck_plate}</Badge> : <Badge className={r.overdue ? "bg-red-600 hover:bg-red-600" : "bg-amber-500 hover:bg-amber-500"}>{r.overdue ? T("overdue", "متأخر") : T("to return", "للإرجاع")}{r.due_at ? ` ${r.due_at}` : ""}</Badge>}</p>)}
        </div>
      )}
    </Card>
  );
}

interface PrepD { id: number; status: string; results_by?: number | null; store_accepted_by?: number | null; store_accept_note?: string | null; client_order_id?: number | null;
  waste?: { id: number; kg: number | string; decision: string; status: string; store_approved_by?: number | null }[] }
/** preparation: the store accepts the weights and grades, and permits destroying */
export function PrepStorePanel({ d, reload }: { d: PrepD; reload: () => void }) {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const [note, setNote] = useState("");
  const [error, setError] = useState("");
  const go = async (path: string, body: object, ok: string) => { setError(""); try { await post(path, body); toast.success(ok); reload(); } catch (e: any) { setError(e.message); } };
  const destroy = (d.waste ?? []).filter((w) => w.decision === "destroy");
  if (d.status !== "Awaiting_Inspection" && !destroy.some((w) => !w.store_approved_by && w.status === "Pending")) return null;
  return (
    <Card className="p-5 space-y-3 border-sky-300">
      <h2 className="font-semibold">{T("The store", "المخزن")}</h2>
      <ErrorBox message={error} />
      {d.status === "Awaiting_Inspection" && (d.store_accepted_by ? <Badge className="bg-emerald-600 hover:bg-emerald-600">{T("Weights and grades accepted by the store", "الأوزان والدرجات معتمدة من المخزن")}{d.store_accept_note ? `: ${d.store_accept_note}` : ""}</Badge>
        : can("prep-orders", "store") ? <div className="flex gap-2"><Input placeholder={T("Note (optional)", "ملاحظة (اختياري)")} value={note} onChange={(e) => setNote(e.target.value)} /><Button onClick={() => go(`/prep-orders/${d.id}/store-accept`, { note: note || undefined }, T("Accepted", "تم الاعتماد"))}>{T("Accept weights and grades", "اعتماد الأوزان والدرجات")}</Button></div>
        : <p className="text-sm text-muted-foreground">{T("Waiting for the store to accept the weights and grades before the final sign-off.", "بانتظار اعتماد المخزن للأوزان والدرجات قبل الاعتماد النهائي.")}</p>)}
      {destroy.map((w) => (
        <p key={w.id} className="text-sm flex items-center gap-2">{T("Destroy", "إعدام")} <span dir="ltr">{w.kg} kg</span>:
          {w.store_approved_by ? <Badge className="bg-emerald-600 hover:bg-emerald-600">{T("store permitted", "بإذن المخزن")}</Badge>
            : can("prep-orders", "store") ? <Button size="sm" variant="outline" onClick={() => go(`/prep-orders/${d.id}/waste/${w.id}/store-approve`, {}, T("Permitted", "تم الإذن"))}>{T("Permit destroying", "الإذن بالإعدام")}</Button>
            : <span className="text-muted-foreground">{T("waiting for the store's permission", "بانتظار إذن المخزن")}</span>}</p>
      ))}
    </Card>
  );
}

/** Finance on an incoming order: stop it with a reason and send it back to a step, or release it */
export function FinanceStopPanel({ d, reload }: { d: { id: number; status: string; finance_hold?: number | boolean; finance_hold_reason?: string | null; finance_back_to?: string | null }; reload: () => void }) {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const [why, setWhy] = useState("");
  const [back, setBack] = useState("hold");
  const [error, setError] = useState("");
  const finance = can("inbound-orders", "finance") || can("gl-entries", "approve");
  const held = !!Number(d.finance_hold);
  const go = async (path: string, body: object, ok: string) => { setError(""); try { await post(path, body); toast.success(ok); setWhy(""); reload(); } catch (e: any) { setError(e.message); } };
  if (!held && (!finance || d.status === "Rejected")) return null;
  return (
    <Card className={`p-4 space-y-2 ${held ? "border-red-400 bg-red-50" : ""}`}>
      <ErrorBox message={error} />
      {held && <p className="text-sm font-semibold text-red-800">{T("Stopped by Finance", "أوقفتها المالية")}: {d.finance_hold_reason}</p>}
      {finance && (held
        ? <Button size="sm" onClick={() => go(`/inbound-orders/${d.id}/resume`, {}, T("Released", "أُعيد التشغيل"))}>{T("Release the order", "إعادة تشغيل الطلبية")}</Button>
        : <div className="flex flex-wrap gap-2 items-center">
            <span className="text-sm font-medium">{T("Finance: stop this order", "المالية: إيقاف الطلبية")}</span>
            <Input className="max-w-xs" placeholder={T("Why", "السبب")} value={why} onChange={(e) => setWhy(e.target.value)} />
            <select aria-label="back to" className="border rounded-md px-2 py-2 text-sm bg-background h-9" value={back} onChange={(e) => setBack(e.target.value)}>
              <option value="hold">{T("Just hold it", "إيقاف مؤقت فقط")}</option><option value="review">{T("Back to the reviewer", "إعادة للمراجع")}</option>
              <option value="store">{T("Back to the store", "إعادة للمخزن")}</option><option value="purchasing">{T("Hold purchasing", "إيقاف الشراء")}</option>
            </select>
            <Button size="sm" variant="destructive" disabled={!why.trim()} onClick={() => go(`/inbound-orders/${d.id}/stop`, { reason: why, back_to: back }, T("Stopped and the people concerned told", "تم الإيقاف وإبلاغ المعنيين"))}>{T("Stop", "إيقاف")}</Button>
          </div>)}
    </Card>
  );
}

/** Finance on a purchase list: approve before buying (how it is paid), reject with a reason, upload the transfer photo */
export function FinanceListPanel({ l, reload }: { l: { id: number; number: string; finance_status: string; finance_note: string | null; payment_terms: string | null; payment_days: number | null; proof_required: number | boolean; proof_attachment_id: number | null; ready: boolean; waiting_for: string | null; totals: { expected_cost: number } }; reload: () => void }) {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const [terms, setTerms] = useState("immediate");
  const [days, setDays] = useState("30");
  const [note, setNote] = useState("");
  const [error, setError] = useState("");
  const finance = can("sourcing", "finance");
  const TERMS: Record<string, [string, string]> = { immediate: ["Paid now (transfer photo)", "دفع فوري (صورة التحويل)"], end_of_month: ["End of the month", "آخر الشهر"], days: ["After days", "بعد عدد أيام"], on_delivery: ["On delivery", "عند الاستلام"] };
  const go = async (fn: () => Promise<unknown>, ok: string) => { setError(""); try { await fn(); toast.success(ok); reload(); } catch (e: any) { setError(e.message); } };
  const openProof = async () => {
    const { API_BASE, tokenStorage } = await import("../../services/api");
    const r = await fetch(`${API_BASE}/sourcing/${l.id}/proof`, { headers: { Authorization: `Bearer ${tokenStorage.get()}`, ...(tokenStorage.getCompany() ? { "X-Company-Id": String(tokenStorage.getCompany()) } : {}) } });
    if (r.ok) window.open(URL.createObjectURL(await r.blob()), "_blank");
  };
  return (
    <div className={`rounded-lg border p-3 space-y-2 ${l.ready ? "border-emerald-300" : "border-amber-300 bg-amber-50"}`}>
      <ErrorBox message={error} />
      <p className="text-sm"><b>{T("Finance", "المالية")}:</b> {l.finance_status === "Approved" ? T("approved", "معتمدة") : l.finance_status === "Rejected" ? T("rejected", "مرفوضة") : T("waiting for approval", "بانتظار الاعتماد")}
        {l.payment_terms && <> · {T(TERMS[l.payment_terms][0], TERMS[l.payment_terms][1])}{l.payment_days ? ` (${l.payment_days})` : ""}</>}
        {l.finance_note && <> · {l.finance_note}</>}{!l.ready && l.waiting_for && <span className="text-amber-800"> · {l.waiting_for}</span>}
        {l.proof_attachment_id && <Button size="sm" variant="link" onClick={openProof}>{T("transfer photo", "صورة التحويل")}</Button>}</p>
      {finance && l.finance_status === "Pending" && (
        <div className="flex flex-wrap gap-2 items-center">
          <span className="text-sm" dir="ltr">{T("expected cost", "التكلفة المتوقعة")} {l.totals.expected_cost.toLocaleString("en-US", { minimumFractionDigits: 2 })}</span>
          <select aria-label="terms" className="border rounded-md px-2 py-2 text-sm bg-background h-9" value={terms} onChange={(e) => setTerms(e.target.value)}>{Object.entries(TERMS).map(([k, v]) => <option key={k} value={k}>{T(v[0], v[1])}</option>)}</select>
          {terms === "days" && <Input aria-label="days" className="w-20" type="number" dir="ltr" value={days} onChange={(e) => setDays(e.target.value)} />}
          <Input className="max-w-xs" placeholder={T("Note (needed to reject)", "ملاحظة (مطلوبة للرفض)")} value={note} onChange={(e) => setNote(e.target.value)} />
          <Button size="sm" onClick={() => go(() => post(`/sourcing/${l.id}/finance`, { action: "approve", payment_terms: terms, payment_days: terms === "days" ? Number(days) : undefined, note: note || undefined }), T("Approved", "تم الاعتماد"))}>{T("Approve", "اعتماد")}</Button>
          <Button size="sm" variant="outline" disabled={!note.trim()} onClick={() => go(() => post(`/sourcing/${l.id}/finance`, { action: "reject", note }), T("Rejected: back to the store", "رُفضت وأُعيدت للمخزن"))}>{T("Reject", "رفض")}</Button>
        </div>
      )}
      {finance && l.finance_status === "Approved" && !!Number(l.proof_required) && !l.proof_attachment_id && (
        <label className="flex items-center gap-2 text-sm">{T("Upload the transfer photo", "ارفع صورة التحويل")}:
          <Input type="file" accept="image/*,application/pdf" className="max-w-xs" onChange={async (e) => { const f = e.target.files?.[0]; if (f) go(async () => post(`/sourcing/${l.id}/proof`, await readFileBase64(f)), T("Uploaded: the buyers can start", "تم الرفع: يمكن للمندوبين البدء")); }} /></label>
      )}
    </div>
  );
}
