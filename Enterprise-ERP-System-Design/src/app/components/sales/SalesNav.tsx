import { ModuleTabs, type ModuleTab } from "../ui/ModuleTabs";

const TABS: ModuleTab[] = [
  ["/sales/inbound", "Orders by e-mail", "الطلبيات الواردة بالبريد", false, true],
  ["/sales", "Client orders", "طلبات العملاء", true, true],
  ["/sales/shipments", "Trucks to clients", "الشاحنات للعملاء", false, true],
  ["/sales/invoices", "Tax invoices", "الفواتير الضريبية", false, true],
  ["/sales/clients", "Client companies", "الشركات العميلة", false, true],
  ["/sales/direct", "Direct sale (walk-in)", "البيع المباشر", false],
  ["/sales/prices", "Selling prices", "أسعار البيع", false],
  ["/sales/recalls", "Recall a batch", "سحب دفعة من العملاء", false],
  ["/sales/intake-setup", "Order set-up", "إعداد الطلبيات", false],
];

export function SalesNav() {
  return <ModuleTabs tabs={TABS} label="sales" />;
}

const SH: Record<string, [string, string, string]> = {
  Draft: ["Being prepared", "قيد التجهيز", "bg-slate-500 hover:bg-slate-500"],
  Loaded: ["Loaded", "تم التحميل", "bg-blue-600 hover:bg-blue-600"],
  Permit_Issued: ["Exit permit issued", "إذن الخروج صادر", "bg-violet-600 hover:bg-violet-600"],
  Dispatched: ["Dispatched", "خرجت الشحنة", "bg-teal-700 hover:bg-teal-700"],
  Delivered: ["Delivered", "تم التسليم", "bg-emerald-700 hover:bg-emerald-700"],
  Cancelled: ["Cancelled", "ملغاة", "bg-slate-400 hover:bg-slate-400"],
};
export const shipmentStatus = (s: string, isRTL: boolean) => { const [en, ar] = SH[s] ?? [s, s]; return isRTL ? ar : en; };
export const shipmentClass = (s: string) => (SH[s] ?? ["", "", ""])[2];
