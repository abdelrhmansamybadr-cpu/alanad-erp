import { useAuth } from "./context/AuthContext";

/**
 * Two layers of tabs.
 *  1. FIXED for every signed-in person (the "My services" section): my day, my leave, my IT tickets, my profile, settings.
 *     They need no permission and only ever show the person's OWN data.
 *  2. BY ROLE (the "My work" section): a page is open only to a person who may VIEW the list it reads. This is the same
 *     rule the server applies, so a hidden tab can never be reached by typing its address (the layout redirects home).
 * The longest matching prefix wins. A path that is not listed is open to everybody (home, /my/*, settings, my tickets).
 */
const PATH_RESOURCE: [string, string, string?][] = [
  ["/inventory/products", "items"], ["/inventory/warehouses", "cold-rooms"], ["/inventory/use-first", "stock"], ["/inventory/adjustments", "stock"],
  ["/inventory/movements", "stock"], ["/inventory/receiving", "deliveries"], ["/inventory/sorting", "sorting-runs"], ["/inventory", "stock"],
  ["/procurement/requests", "purchase-requests"], ["/procurement/purchase-orders", "purchase-orders"], ["/procurement/market", "market-purchases"],
  ["/procurement/entry-permits", "entry-permits"], ["/procurement/fleet", "vehicles"], ["/procurement/suppliers", "suppliers"],
  ["/procurement/prices", "supplier-prices"], ["/procurement", "purchase-orders"],
  ["/production/specs", "prep-specs"], ["/production/packing", "pack-orders"], ["/production/food-safety", "haccp-logs"],
  ["/production/reports", "production-reports"], ["/production", "prep-orders"],
  ["/accounting/invoices", "ap-invoices"], ["/accounting/payments", "ap-payments"], ["/accounting/ledger", "gl-entries"],
  ["/accounting/reports", "finance-reports"], ["/accounting/receipts", "ar-receipts"], ["/accounting/credit-notes", "ar-credit-notes"],
  ["/accounting/treasury", "treasury"], ["/accounting/reconciliation", "treasury"], ["/accounting/petty-cash", "petty-cash"], ["/accounting/payroll", "payroll-runs"],
  ["/accounting/assets", "fixed-assets"], ["/accounting/budgets", "budgets"], ["/accounting/statements", "finance-reports"], ["/accounting/closing", "finance-close"],
  ["/accounting/adjustments", "ar-refunds"], ["/accounting/followups", "ar-followups"], ["/accounting/account-ledger", "finance-reports"], ["/accounting/recurring", "recurring-journals"], ["/accounting/opening", "opening-balances"], ["/accounting", "ap-invoices"],
  ["/sales/inbound", "inbound-orders"], ["/sales/intake-setup", "intake-setup"], ["/sales/direct", "direct-sales"], ["/sales/clients", "client-overview"],
  ["/inventory/returns", "supplier-returns"], ["/production/queue", "prep-orders"],
  ["/procurement/sourcing", "sourcing"], ["/procurement/my-buying", "sourcing", "buy"], ["/procurement/pricing", "price-weeks"],
  ["/sales/shipments", "shipments"], ["/sales/invoices", "sales-invoices"], ["/sales/prices", "sales-prices"], ["/sales/recalls", "recalls"], ["/sales", "client-orders"],
  ["/hr/employees", "employees"], ["/hr/leave", "hr-leaves"], ["/hr/expiry", "hr-expiry"], ["/hr", "hr-expiry"],
  ["/it/assets", "it-assets"],
  ["/reports", "factory-reports"], ["/projects", "projects"],
  ["/admin", "admin", "manage"], ["/downloads", "admin", "manage"], ["/design-system", "admin", "manage"], ["/client-proposal-ar", "admin", "manage"],
];

function rule(path: string): [string, string] | null {
  let best: [string, string, string?] | null = null;
  for (const e of PATH_RESOURCE) {
    if ((path === e[0] || path.startsWith(e[0] + "/")) && (!best || e[0].length > best[0].length)) best = e;
  }
  return best ? [best[1], best[2] ?? "view"] : null;
}

/** The tabs of each work module, in the order of the module's tab bar. The sidebar opens the first one the person may see. */
export const MODULE_TABS: Record<string, string[]> = {
  inventory: ["/inventory", "/inventory/products", "/inventory/warehouses", "/inventory/use-first", "/inventory/adjustments", "/inventory/movements", "/inventory/receiving", "/inventory/sorting", "/inventory/returns"],
  procurement: ["/procurement", "/procurement/requests", "/procurement/purchase-orders", "/procurement/sourcing", "/procurement/my-buying", "/procurement/pricing", "/procurement/market", "/procurement/entry-permits", "/procurement/fleet", "/procurement/suppliers", "/procurement/prices"],
  production: ["/production", "/production/specs", "/production/packing", "/production/food-safety", "/production/reports", "/production/queue"],
  accounting: ["/accounting", "/accounting/invoices", "/accounting/payments", "/accounting/receipts", "/accounting/credit-notes", "/accounting/treasury", "/accounting/reconciliation", "/accounting/petty-cash",
    "/accounting/payroll", "/accounting/assets", "/accounting/ledger", "/accounting/budgets", "/accounting/statements", "/accounting/reports", "/accounting/closing",
    "/accounting/adjustments", "/accounting/followups", "/accounting/account-ledger", "/accounting/recurring", "/accounting/opening"],
  sales: ["/sales", "/sales/inbound", "/sales/direct", "/sales/clients", "/sales/intake-setup", "/sales/shipments", "/sales/invoices", "/sales/prices", "/sales/recalls"],
  hr: ["/hr", "/hr/employees", "/hr/leave", "/hr/expiry"],
  reports: ["/reports"],
};

export function useAccess() {
  const { can, me } = useAuth();
  /** the department head switched this tab off for this person (the server refuses changes through it too) */
  const limitedOut = (path: string): boolean => {
    const limits = me?.tab_limits ?? {};
    for (const [mod, tabs] of Object.entries(MODULE_TABS)) {
      const allowed = limits[mod];
      if (!allowed) continue;
      const tab = tabs.filter((t) => path === t || path.startsWith(t + "/")).sort((a, b) => b.length - a.length)[0];
      if (tab && !allowed.includes(tab)) return true;
    }
    return false;
  };
  /** may this person open this page? (the same check as the server, on the list the page reads) */
  const canOpen = (path: string): boolean => {
    if (path === "/team-access") return can("admin", "manage") || (me?.heads_departments ?? []).length > 0;
    if (limitedOut(path)) return false;
    if (path === "/accounting/petty-cash" && me?.holds_petty_cash) return true;   // whoever holds a float records its expenses (the server shows only their own)
    const r = rule(path);
    return r ? can(r[0], r[1]) : true;
  };
  /** the first tab of a module this person may open, or null when the module is not theirs */
  const firstTab = (module: string): string | null => (MODULE_TABS[module] ?? []).find(canOpen) ?? null;
  /** IT staff work the whole queue; everybody else only has "my tickets" in the fixed section */
  const itStaff = can("it-tickets", "work") || can("it-tickets", "manage");
  return { canOpen, firstTab, itStaff, hasEmployee: !!me?.has_employee, holdsPettyCash: !!me?.holds_petty_cash };
}
