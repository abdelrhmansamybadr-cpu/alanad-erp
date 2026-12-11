import { useState } from "react";
import { toast } from "sonner";
import { Card } from "../../components/ui/card";
import { Badge } from "../../components/ui/badge";
import { Button } from "../../components/ui/button";
import { Input } from "../../components/ui/input";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "../../components/ui/table";
import { useI18n } from "../../context/I18nContext";
import { useAuth } from "../../context/AuthContext";
import { useApi, post } from "../../hooks/useApi";
import { ErrorBox, Field, selectClass, nm } from "../../components/inventory/common";
import { InventoryNav } from "../../components/inventory/InventoryNav";
import { readFileBase64 } from "../../components/operations/panels";

interface Ret { id: number; number: string; source: string; item_name: string; item_name_ar: string | null; supplier_name: string | null; delivery_number: string | null; kg: number; deal: string | null; due_at: string | null;
  reason: string; status: string; truck_plate: string | null; driver_name: string | null; returned_at: string | null; overdue: boolean; created_at: string }
interface Batch { batch_id: number; batch_no: string; item_name: string; qty: number; expiry_date: string }
const SRC: Record<string, [string, string]> = { gate: ["At the gate", "عند البوابة"], gate_sort: ["Sorted at the gate", "فرز البوابة"], preparation: ["Rejected by preparation", "رفض التجهيز"] };

/** everything going back to the sellers: what is still to send, the one-day deadlines, the truck that took it; preparation rejects a lot here */
export function SupplierReturns() {
  const { isRTL } = useI18n();
  const { can } = useAuth();
  const T = (en: string, ar: string) => (isRTL ? ar : en);
  const [status, setStatus] = useState("open");
  const list = useApi<Ret[]>(`/supplier-returns${status === "open" ? "" : `?status=${status}`}`);
  const stock = useApi<Batch[]>(can("supplier-returns", "create") ? "/stock/balance" : null);
  const [truck, setTruck] = useState<Record<number, { plate: string; driver: string }>>({});
  const [lot, setLot] = useState<{ batch_id: string; kg: string; reason: string; file?: File }>({ batch_id: "", kg: "", reason: "" });
  const [error, setError] = useState("");
  const align = isRTL ? "text-right" : "text-left";
  const rows = (list.data ?? []).filter((r) => status !== "open" || ["Pending", "Pending_store"].includes(r.status));
  const go = async (fn: () => Promise<unknown>, ok: string) => { setError(""); try { await fn(); toast.success(ok); list.reload(); } catch (e: any) { setError(e.message); } };

  return (
    <div className="space-y-6">
      <InventoryNav />
      <div>
        <h1 className="text-3xl font-bold">{T("Returns to sellers", "المرتجعات للبائعين")}</h1>
        <p className="text-muted-foreground mt-1">{T("Goods going back to the sellers: from the gate, from sorting at the gate, or a lot preparation rejected. A one-day return shows its deadline; record the truck that took it.", "البضاعة التي تُرجع للبائعين: من البوابة أو من فرز البوابة أو دفعة رفضها التجهيز. المرتجع خلال يوم يظهر بموعده، وسجّل الشاحنة التي أخذته.")}</p>
      </div>
      <ErrorBox message={list.error || error} />
      {can("supplier-returns", "create") && (
        <Card className="p-5 space-y-3">
          <h2 className="font-semibold">{T("Preparation: reject a lot (too much low grade)", "التجهيز: رفض دفعة (نسبة الضعيف كبيرة)")}</h2>
          <div className="grid grid-cols-1 md:grid-cols-4 gap-3 items-end">
            <Field id="rl_b" label={T("Batch", "الدفعة")}><select id="rl_b" className={selectClass} value={lot.batch_id} onChange={(e) => setLot({ ...lot, batch_id: e.target.value })}><option value="">…</option>{stock.data?.map((b) => <option key={b.batch_id} value={b.batch_id}>{b.batch_no} · {b.item_name} · {b.qty} kg</option>)}</select></Field>
            <Field id="rl_k" label={T("kg to return", "الكمية (كجم)")}><Input id="rl_k" type="number" dir="ltr" value={lot.kg} onChange={(e) => setLot({ ...lot, kg: e.target.value })} /></Field>
            <Field id="rl_r" label={T("Report: why", "التقرير: السبب")}><Input id="rl_r" value={lot.reason} onChange={(e) => setLot({ ...lot, reason: e.target.value })} /></Field>
            <Field id="rl_f" label={T("Photo / report file (optional)", "صورة / ملف التقرير (اختياري)")}><Input id="rl_f" type="file" accept="image/*,application/pdf" onChange={(e) => setLot({ ...lot, file: e.target.files?.[0] })} /></Field>
          </div>
          <Button disabled={!lot.batch_id || !lot.kg || !lot.reason.trim()} onClick={() => go(async () => { const f = lot.file ? await readFileBase64(lot.file) : null; await post("/supplier-returns/reject-lot", { batch_id: Number(lot.batch_id), kg: Number(lot.kg), reason: lot.reason, report_base64: f?.file_base64, report_name: f?.file_name }); setLot({ batch_id: "", kg: "", reason: "" }); }, T("Sent to the store", "أُرسل للمخزن"))}>{T("Reject and send to the store", "رفض وإرسال للمخزن")}</Button>
        </Card>
      )}
      <div className="flex gap-2">{[["open", "To do", "المطلوب"], ["Returned", "Returned", "تم إرجاعها"], ["", "All", "الكل"]].map(([k, en, ar]) => <Button key={k} size="sm" variant={status === k ? "default" : "outline"} onClick={() => setStatus(k)}>{T(en, ar)}</Button>)}</div>
      <Card className="p-6 overflow-x-auto">
        <Table>
          <TableHeader><TableRow>
            <TableHead className={align}>{T("Return", "المرتجع")}</TableHead><TableHead className={align}>{T("From", "المصدر")}</TableHead><TableHead className={align}>{T("Item", "الصنف")}</TableHead>
            <TableHead className={align}>kg</TableHead><TableHead className={align}>{T("Seller", "البائع")}</TableHead><TableHead className={align}>{T("Why", "السبب")}</TableHead><TableHead className={align}>{T("Status", "الحالة")}</TableHead><TableHead />
          </TableRow></TableHeader>
          <TableBody>
            {rows.map((r) => (
              <TableRow key={r.id} className={r.overdue ? "bg-red-50" : ""}>
                <TableCell className="font-mono">{r.number}</TableCell>
                <TableCell className="text-sm">{T(SRC[r.source][0], SRC[r.source][1])}{r.delivery_number ? ` · ${r.delivery_number}` : ""}</TableCell>
                <TableCell>{nm(isRTL, r.item_name, r.item_name_ar)}</TableCell><TableCell dir="ltr" className="font-mono">{r.kg}</TableCell>
                <TableCell>{r.supplier_name ?? "—"}</TableCell><TableCell className="text-sm max-w-xs">{r.reason}</TableCell>
                <TableCell>{r.status === "Returned" ? <Badge className="bg-emerald-600 hover:bg-emerald-600">{T("returned", "أُرجعت")} · {r.truck_plate}</Badge>
                  : r.status === "Pending_store" ? <Badge className="bg-sky-600 hover:bg-sky-600">{T("store to approve", "بانتظار المخزن")}</Badge>
                  : <Badge className={r.overdue ? "bg-red-600 hover:bg-red-600" : "bg-amber-500 hover:bg-amber-500"}>{r.overdue ? T("OVERDUE", "متأخر") : T("to return", "للإرجاع")}{r.due_at ? <span dir="ltr" className="ms-1">{r.due_at}</span> : null}</Badge>}</TableCell>
                <TableCell className="whitespace-nowrap">
                  {r.status === "Pending_store" && can("supplier-returns", "store") && <span className="flex gap-1">
                    <Button size="sm" onClick={() => go(() => post(`/supplier-returns/${r.id}/store-approve`, { deal: "full" }), T("Taken out of stock", "أُخرجت من المخزون"))}>{T("Approve (return)", "اعتماد (إرجاع)")}</Button>
                    <Button size="sm" variant="outline" onClick={() => go(() => post(`/supplier-returns/${r.id}/store-approve`, { deal: "one_day" }), T("Taken out of stock", "أُخرجت من المخزون"))}>{T("Within one day", "خلال يوم")}</Button></span>}
                  {r.status === "Pending" && can("supplier-returns", "store") && <span className="flex gap-1">
                    <Input aria-label="truck" className="w-24" placeholder={T("truck", "الشاحنة")} dir="ltr" value={truck[r.id]?.plate ?? ""} onChange={(e) => setTruck((s) => ({ ...s, [r.id]: { plate: e.target.value, driver: s[r.id]?.driver ?? "" } }))} />
                    <Input aria-label="driver" className="w-28" placeholder={T("driver", "السائق")} value={truck[r.id]?.driver ?? ""} onChange={(e) => setTruck((s) => ({ ...s, [r.id]: { plate: s[r.id]?.plate ?? "", driver: e.target.value } }))} />
                    <Button size="sm" disabled={!truck[r.id]?.plate} onClick={() => go(() => post(`/supplier-returns/${r.id}/returned`, { truck_plate: truck[r.id].plate, driver_name: truck[r.id].driver || undefined }), T("Recorded", "تم التسجيل"))}>{T("Left", "خرجت")}</Button></span>}
                </TableCell>
              </TableRow>
            ))}
            {list.data && rows.length === 0 && <TableRow><TableCell colSpan={8} className="text-center text-muted-foreground">{T("Nothing here", "لا شيء هنا")}</TableCell></TableRow>}
          </TableBody>
        </Table>
      </Card>
    </div>
  );
}
