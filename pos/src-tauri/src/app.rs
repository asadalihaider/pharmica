//! The Tauri app: opens the shell on the counter's data directory and exposes it to the
//! React sale screen (with customer selection), shift panel, lock screen, status banners and
//! journal setting as commands. Calls run on blocking threads, never on the UI thread.

use std::path::PathBuf;
use std::sync::{Arc, Mutex};

use serde::{Deserialize, Serialize};
use tauri::Manager;

use crate::keystore::SystemKeyStore;
use crate::printer::Printer;
use crate::transport::HttpTransport;
use crate::{
    Bill, BillDetail, BillDiscount, Cashier, CatalogPack, ClockCheck, CompletedKhataPayment,
    CompletedPayout, CompletedRefund, CustomerInput, CustomerRow, CustomerSummary, ExchangeCredit,
    FoundBill, Identity, KhataPaymentInput, NoBillReturnInput, PayoutInput, PickBatch, Pos,
    Prescriber, PrescriptionInput, PromoCode, ProvisionalLineInput, ReturnInput, ReturnLineInput,
    SaleInput, SaleLineInput, Shift, ShiftClosing, ShiftSummary, Substitute, TenderInput,
    TodaySales,
};

type Shell = Arc<Mutex<Pos>>;

/// Credential Manager service name for the database and device keys.
const KEY_SERVICE: &str = "PharmicaPro POS";

#[derive(Deserialize)]
struct SaleDraft {
    cashier_user_id: Option<i64>,
    #[serde(default)]
    lines: Vec<SaleLineInput>,
    /// Items not in the catalog (CAT-3, Q-214).
    #[serde(default)]
    provisional_lines: Vec<ProvisionalLineInput>,
    #[serde(default)]
    tenders: Vec<TenderInput>,
    #[serde(default)]
    customer: Option<CustomerInput>,
    #[serde(default)]
    cash_rounding_paisa: i64,
    #[serde(default)]
    bill_discount: Option<BillDiscount>,
    /// The name printed on the bill (ACC-1, Q-128).
    #[serde(default)]
    bill_name: Option<String>,
    /// The promo code applied, as stored (PRM-2, Q-129).
    #[serde(default)]
    promo_code: Option<String>,
    /// Items given back in an exchange (RET-1, Q-162).
    #[serde(default)]
    exchange: Option<ExchangeCredit>,
    /// A manager's stock override for lines beyond counted stock (STK-5, Q-194).
    #[serde(default)]
    stock_override_approval_id: Option<String>,
    /// The "Medicines checked" tap (RX-1, Q-234).
    #[serde(default)]
    medicines_checked: bool,
    /// The prescription for every line that needs one (RX-1, RX-4, Q-235).
    #[serde(default)]
    prescription: Option<PrescriptionInput>,
    /// Who dispensed, when not the cashier; confirmed with their PIN (PRM-3, Q-238).
    #[serde(default)]
    dispensed_by_user_id: Option<i64>,
}

/// A return against a bill from the Returns screen (RET-1, Q-162).
#[derive(Deserialize)]
struct ReturnDraft {
    cashier_user_id: Option<i64>,
    receipt_number: String,
    lines: Vec<ReturnLineInput>,
}

/// A return without a bill (RET-2, Q-162).
#[derive(Deserialize)]
struct NoBillReturnDraft {
    cashier_user_id: Option<i64>,
    lines: Vec<SaleLineInput>,
    reason: String,
    #[serde(default)]
    reason_note: Option<String>,
    approval_id: String,
}

/// A cancellation or void from the Bills screen (RET-3, Q-162); a void carries its approval.
#[derive(Deserialize)]
struct ReversalDraft {
    cashier_user_id: Option<i64>,
    receipt_number: String,
    reason: String,
    #[serde(default)]
    approval_id: Option<String>,
}

#[derive(Deserialize)]
struct PayoutDraft {
    cashier_user_id: Option<i64>,
    amount_paisa: i64,
    reason: String,
    #[serde(default)]
    note: Option<String>,
}

/// A khata payment from the Customers screen (SYN-1, Q-158).
#[derive(Deserialize)]
struct KhataPaymentDraft {
    cashier_user_id: Option<i64>,
    customer_id: i64,
    amount_paisa: i64,
    method: String,
    #[serde(default)]
    reference: Option<String>,
}

#[derive(Deserialize)]
struct CloseDraft {
    cashier_user_id: Option<i64>,
    counted_cash_paisa: i64,
}

/// The cashier named by the screen, else the one who unlocked the counter.
fn cashier(id: Option<i64>, pos: &mut Pos) -> Result<i64, crate::Error> {
    match id {
        Some(id) => Ok(id),
        None => pos
            .current_user_id()?
            .ok_or_else(|| crate::Error::Invalid("unlock the counter first".into())),
    }
}

#[derive(Serialize)]
struct Completed {
    receipt_number: String,
    printed: bool,
    shift_opened: bool,
}

/// What the status banners show (SYN-2, SYN-4).
#[derive(Serialize)]
struct Status {
    journal_status: String,
    journal_status_since: String,
    /// The journal is on the counter's own disk (Q-140).
    journal_same_volume: bool,
    lease_lapsed: bool,
    /// The last sync said the store is unpaid: new sales and pay-outs are refused (PRM-6, Q-219).
    store_unpaid: bool,
    /// Documents held that the server has not acknowledged (SYN-5).
    bills_waiting: i64,
    /// The store's bill discount limit, a whole percent (PRM-2, Q-127).
    max_discount_percent: i64,
    /// The journal folder set, or None (Q-143).
    journal_folder: Option<String>,
    /// When the counter last synced in full, RFC 3339; None before the first (Q-143).
    last_sync_at: Option<String>,
    /// The licence lease's expiry, RFC 3339, when a lease is held (SYN-4).
    lease_expires_at: Option<String>,
    /// The store's name from the last sync, for the top bar and lock screen (Q-146).
    store_name: Option<String>,
}

async fn with_shell<T: Send + 'static>(
    shell: Shell,
    f: impl FnOnce(&mut Pos) -> Result<T, crate::Error> + Send + 'static,
) -> Result<T, String> {
    tauri::async_runtime::spawn_blocking(move || {
        let mut pos = shell
            .lock()
            .map_err(|_| "the shell is unavailable".to_string())?;
        f(&mut pos).map_err(|e| e.to_string())
    })
    .await
    .map_err(|e| e.to_string())?
}

#[tauri::command]
async fn catalog(shell: tauri::State<'_, Shell>) -> Result<Vec<CatalogPack>, String> {
    with_shell(shell.inner().clone(), |pos| pos.catalog()).await
}

/// The product's batches for the counter's pick, soonest expiry first (SAF-1, Q-204).
#[tauri::command]
async fn batches_for_pick(
    shell: tauri::State<'_, Shell>,
    product_id: i64,
) -> Result<Vec<PickBatch>, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.batches_for_pick(product_id)
    })
    .await
}

#[tauri::command]
async fn complete_sale(
    shell: tauri::State<'_, Shell>,
    sale: SaleDraft,
    utc_offset_minutes: i32,
) -> Result<Completed, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_utc_offset_minutes(utc_offset_minutes);
        // The cashier who unlocked the counter, unless the screen names one.
        let cashier_user_id = cashier(sale.cashier_user_id, pos)?;
        let input = SaleInput {
            cashier_user_id,
            lines: sale.lines,
            provisional_lines: sale.provisional_lines,
            tenders: sale.tenders,
            customer: sale.customer,
            cash_rounding_paisa: sale.cash_rounding_paisa,
            bill_discount: sale.bill_discount,
            bill_name: sale.bill_name,
            promo_code: sale.promo_code,
            exchange: sale.exchange,
            stock_override_approval_id: sale.stock_override_approval_id,
            medicines_checked: sale.medicines_checked,
            prescription: sale.prescription,
            dispensed_by_user_id: sale.dispensed_by_user_id,
        };
        let done = pos.complete_sale(&input)?;
        Ok(Completed {
            receipt_number: done.receipt_number,
            printed: done.printed,
            shift_opened: done.shift_opened,
        })
    })
    .await
}

/// A call that waits for the server: it takes the shell for each step itself, so a slow connection
/// never holds up a sale (SYN-4).
async fn through_server<T: Send + 'static>(
    shell: Shell,
    f: impl FnOnce(&Mutex<Pos>) -> Result<T, crate::Error> + Send + 'static,
) -> Result<T, String> {
    tauri::async_runtime::spawn_blocking(move || f(&shell).map_err(|e| e.to_string()))
        .await
        .map_err(|e| e.to_string())?
}

/// The sales this counter holds, newest first (SYN-5, Q-126).
#[tauri::command]
async fn bills(shell: tauri::State<'_, Shell>) -> Result<Vec<Bill>, String> {
    with_shell(shell.inner().clone(), |pos| pos.bills()).await
}

/// One held bill's lines, discount, tenders and total, from its stored document (Q-137).
#[tauri::command]
async fn bill_detail(shell: tauri::State<'_, Shell>, doc_id: String) -> Result<BillDetail, String> {
    with_shell(shell.inner().clone(), move |pos| pos.bill_detail(&doc_id)).await
}

/// The open shift's sales by method, pay-outs and expected cash so far (Q-137).
#[tauri::command]
async fn shift_summary(shell: tauri::State<'_, Shell>) -> Result<Option<ShiftSummary>, String> {
    with_shell(shell.inner().clone(), |pos| pos.shift_summary()).await
}

/// "Medicines on screen" for this counter (Q-136).
#[tauri::command]
async fn medicines_on_screen(shell: tauri::State<'_, Shell>) -> Result<i64, String> {
    with_shell(shell.inner().clone(), |pos| pos.medicines_on_screen()).await
}

/// Sets "Medicines on screen"; an owner or manager only (Q-088, Q-136).
#[tauri::command]
async fn set_medicines_on_screen(shell: tauri::State<'_, Shell>, count: i64) -> Result<(), String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_medicines_on_screen(count)
    })
    .await
}

/// Prints a held bill again; no new document and no server call (SYN-5).
#[tauri::command]
async fn reprint(shell: tauri::State<'_, Shell>, doc_id: String) -> Result<(), String> {
    with_shell(shell.inner().clone(), move |pos| pos.reprint(&doc_id)).await
}

#[tauri::command]
async fn today_sales(
    shell: tauri::State<'_, Shell>,
    utc_offset_minutes: i32,
) -> Result<TodaySales, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_utc_offset_minutes(utc_offset_minutes);
        pos.today_sales()
    })
    .await
}

#[tauri::command]
async fn search_customers(
    shell: tauri::State<'_, Shell>,
    query: String,
) -> Result<Vec<CustomerSummary>, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.search_customers(&query)
    })
    .await
}

#[tauri::command]
async fn create_customer(
    shell: tauri::State<'_, Shell>,
    name: String,
    phone: String,
) -> Result<CustomerSummary, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.create_customer(&name, &phone)
    })
    .await
}

#[tauri::command]
async fn record_payout(
    shell: tauri::State<'_, Shell>,
    payout: PayoutDraft,
    utc_offset_minutes: i32,
) -> Result<CompletedPayout, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_utc_offset_minutes(utc_offset_minutes);
        let input = PayoutInput {
            cashier_user_id: cashier(payout.cashier_user_id, pos)?,
            amount_paisa: payout.amount_paisa,
            reason: payout.reason,
            note: payout.note,
        };
        pos.record_payout(&input)
    })
    .await
}

#[tauri::command]
async fn customer_rows(shell: tauri::State<'_, Shell>) -> Result<Vec<CustomerRow>, String> {
    with_shell(shell.inner().clone(), |pos| pos.customer_rows()).await
}

#[tauri::command]
async fn record_khata_payment(
    shell: tauri::State<'_, Shell>,
    payment: KhataPaymentDraft,
    utc_offset_minutes: i32,
) -> Result<CompletedKhataPayment, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_utc_offset_minutes(utc_offset_minutes);
        let input = KhataPaymentInput {
            cashier_user_id: cashier(payment.cashier_user_id, pos)?,
            customer_id: payment.customer_id,
            amount_paisa: payment.amount_paisa,
            method: payment.method,
            reference: payment.reference,
        };
        pos.record_khata_payment(&input)
    })
    .await
}

/// A bill to return against, by its receipt number (RET-1, Q-162).
#[tauri::command]
async fn find_bill(
    shell: tauri::State<'_, Shell>,
    receipt_number: String,
) -> Result<Option<FoundBill>, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.find_bill(&receipt_number)
    })
    .await
}

/// How much cash the shift may still refund offline; None online (RET-1, Q-162).
#[tauri::command]
async fn offline_refund_left(shell: tauri::State<'_, Shell>) -> Result<Option<i64>, String> {
    with_shell(shell.inner().clone(), |pos| pos.offline_refund_left()).await
}

/// How many days after a sale a return is accepted (RET-1, Q-163).
#[tauri::command]
async fn return_window_days(shell: tauri::State<'_, Shell>) -> Result<i64, String> {
    with_shell(shell.inner().clone(), |pos| pos.return_window_days()).await
}

#[tauri::command]
async fn record_return(
    shell: tauri::State<'_, Shell>,
    refund: ReturnDraft,
    utc_offset_minutes: i32,
) -> Result<CompletedRefund, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_utc_offset_minutes(utc_offset_minutes);
        let input = ReturnInput {
            cashier_user_id: cashier(refund.cashier_user_id, pos)?,
            receipt_number: refund.receipt_number,
            lines: refund.lines,
        };
        pos.record_return(&input)
    })
    .await
}

#[tauri::command]
async fn record_return_without_bill(
    shell: tauri::State<'_, Shell>,
    refund: NoBillReturnDraft,
    utc_offset_minutes: i32,
) -> Result<CompletedRefund, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_utc_offset_minutes(utc_offset_minutes);
        let input = NoBillReturnInput {
            cashier_user_id: cashier(refund.cashier_user_id, pos)?,
            lines: refund.lines,
            reason: refund.reason,
            reason_note: refund.reason_note,
            approval_id: refund.approval_id,
        };
        pos.record_return_without_bill(&input)
    })
    .await
}

/// Cancels an unsynced bill of this counter, or voids a synced bill when an approval is given
/// (RET-3, Q-162).
#[tauri::command]
async fn reverse_sale(
    shell: tauri::State<'_, Shell>,
    reversal: ReversalDraft,
    utc_offset_minutes: i32,
) -> Result<CompletedRefund, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_utc_offset_minutes(utc_offset_minutes);
        let cashier_user_id = cashier(reversal.cashier_user_id, pos)?;
        match reversal.approval_id {
            Some(approval_id) => pos.void_sale(
                cashier_user_id,
                &reversal.receipt_number,
                &reversal.reason,
                &approval_id,
            ),
            None => pos.cancel_sale(cashier_user_id, &reversal.receipt_number, &reversal.reason),
        }
    })
    .await
}

/// An approval given online by a user with the permission, with their own PIN (PRM-2, Q-162).
#[tauri::command]
async fn request_approval(
    shell: tauri::State<'_, Shell>,
    action: String,
    approver_user_id: i64,
    pin: String,
) -> Result<String, String> {
    through_server(shell.inner().clone(), move |shell| {
        crate::request_approval_shared(shell, &action, approver_user_id, &pin)
    })
    .await
}

#[tauri::command]
async fn open_shift(
    shell: tauri::State<'_, Shell>,
    opening_float_paisa: i64,
    utc_offset_minutes: i32,
) -> Result<Shift, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_utc_offset_minutes(utc_offset_minutes);
        pos.open_shift(opening_float_paisa)
    })
    .await
}

#[tauri::command]
async fn current_shift(shell: tauri::State<'_, Shell>) -> Result<Option<Shift>, String> {
    with_shell(shell.inner().clone(), |pos| pos.current_shift()).await
}

#[tauri::command]
async fn close_shift(
    shell: tauri::State<'_, Shell>,
    close: CloseDraft,
    utc_offset_minutes: i32,
) -> Result<ShiftClosing, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_utc_offset_minutes(utc_offset_minutes);
        let cashier_user_id = cashier(close.cashier_user_id, pos)?;
        pos.close_shift(cashier_user_id, close.counted_cash_paisa)
    })
    .await
}

#[tauri::command]
async fn register(shell: tauri::State<'_, Shell>, code: String) -> Result<Identity, String> {
    with_shell(shell.inner().clone(), move |pos| pos.register(&code)).await
}

#[tauri::command]
async fn sync(shell: tauri::State<'_, Shell>) -> Result<(), String> {
    through_server(shell.inner().clone(), crate::sync_shared).await
}

#[tauri::command]
async fn identity(shell: tauri::State<'_, Shell>) -> Result<Option<Identity>, String> {
    with_shell(shell.inner().clone(), |pos| pos.identity()).await
}

#[tauri::command]
async fn open_shift_confirmed(
    shell: tauri::State<'_, Shell>,
    opening_float_paisa: i64,
    confirmed_date: String,
    utc_offset_minutes: i32,
) -> Result<Shift, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_utc_offset_minutes(utc_offset_minutes);
        pos.open_shift_confirmed(opening_float_paisa, &confirmed_date)
    })
    .await
}

#[tauri::command]
async fn check_clock(
    shell: tauri::State<'_, Shell>,
    utc_offset_minutes: i32,
) -> Result<ClockCheck, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_utc_offset_minutes(utc_offset_minutes);
        pos.check_clock()
    })
    .await
}

/// Called at least once a minute: the lease checkpoint and the inactivity lock (Q-078, Q-079).
#[tauri::command]
async fn tick(shell: tauri::State<'_, Shell>) -> Result<bool, String> {
    with_shell(shell.inner().clone(), |pos| {
        pos.tick()?;
        pos.is_locked()
    })
    .await
}

/// Input on the window (a key or a click).
#[tauri::command]
async fn touch(shell: tauri::State<'_, Shell>) -> Result<(), String> {
    with_shell(shell.inner().clone(), |pos| pos.touch()).await
}

/// "Log out": locks the counter now, keeping the sale in progress (SYN-7).
#[tauri::command]
async fn lock(shell: tauri::State<'_, Shell>) -> Result<(), String> {
    with_shell(shell.inner().clone(), |pos| pos.lock()).await
}

/// The cashier who unlocked the counter, for the avatar and name (SYN-7).
#[tauri::command]
async fn current_user_id(shell: tauri::State<'_, Shell>) -> Result<Option<i64>, String> {
    with_shell(shell.inner().clone(), |pos| pos.current_user_id()).await
}

#[tauri::command]
async fn is_locked(shell: tauri::State<'_, Shell>) -> Result<bool, String> {
    with_shell(shell.inner().clone(), |pos| pos.is_locked()).await
}

#[tauri::command]
async fn cashiers(shell: tauri::State<'_, Shell>) -> Result<Vec<Cashier>, String> {
    with_shell(shell.inner().clone(), |pos| pos.cashiers()).await
}

#[tauri::command]
async fn unlock(shell: tauri::State<'_, Shell>, user_id: i64, pin: String) -> Result<(), String> {
    with_shell(shell.inner().clone(), move |pos| pos.unlock(user_id, &pin)).await
}

/// Another user enters their PIN to be named as dispenser on the next bill (PRM-3, Q-238).
#[tauri::command]
async fn confirm_dispenser(
    shell: tauri::State<'_, Shell>,
    user_id: i64,
    pin: String,
) -> Result<(), String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.confirm_dispenser(user_id, &pin)
    })
    .await
}

/// The other brands of the same verified medicine, those in stock first (SAF-3, Q-249).
#[tauri::command]
async fn substitutes(
    shell: tauri::State<'_, Shell>,
    product_id: i64,
) -> Result<Vec<Substitute>, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.substitutes(product_id)
    })
    .await
}

/// A qualified person confirms one brand in place of another; the confirmation goes on the bill
/// line (SAF-3, Q-251).
#[tauri::command]
async fn confirm_substitute(
    shell: tauri::State<'_, Shell>,
    requested_product_id: i64,
    product_id: i64,
    user_id: i64,
    pin: Option<String>,
) -> Result<String, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.confirm_substitute(requested_product_id, product_id, user_id, pin.as_deref())
    })
    .await
}

/// The store's prescribers matching a name or registration number, offline (RX-4, Q-237).
#[tauri::command]
async fn search_prescribers(
    shell: tauri::State<'_, Shell>,
    query: String,
) -> Result<Vec<Prescriber>, String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.search_prescribers(&query)
    })
    .await
}

#[tauri::command]
async fn status(shell: tauri::State<'_, Shell>) -> Result<Status, String> {
    with_shell(shell.inner().clone(), |pos| {
        let journal = pos.journal_status()?;
        Ok(Status {
            journal_status: journal.status,
            journal_status_since: journal.since,
            journal_same_volume: journal.same_volume,
            lease_lapsed: pos.lease_lapsed()?,
            store_unpaid: pos.store_unpaid()?,
            bills_waiting: pos.documents_waiting()?,
            max_discount_percent: pos.max_discount_percent()?,
            journal_folder: pos.journal_folder()?,
            last_sync_at: pos.last_sync_at()?,
            lease_expires_at: pos.lease()?.map(|l| l.expires_at),
            store_name: pos.store_name()?,
        })
    })
    .await
}

/// Whether the POS is unlocked by an owner or manager, who may change its settings (Q-088).
#[tauri::command]
async fn may_change_settings(shell: tauri::State<'_, Shell>) -> Result<bool, String> {
    with_shell(shell.inner().clone(), |pos| pos.may_change_settings()).await
}

/// The journal folder on a second drive or USB stick, set by an owner or manager (SYN-2, Q-077,
/// Q-088).
#[tauri::command]
async fn set_journal_folder(shell: tauri::State<'_, Shell>, folder: String) -> Result<(), String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_journal_folder(&PathBuf::from(folder))
    })
    .await
}

/// This counter's language, "en" or "ur" (LOC-1, Q-130).
#[tauri::command]
async fn language(shell: tauri::State<'_, Shell>) -> Result<String, String> {
    with_shell(shell.inner().clone(), |pos| pos.language()).await
}

/// Chooses this counter's language; anyone at the counter may (LOC-1, Q-130).
#[tauri::command]
async fn set_language(shell: tauri::State<'_, Shell>, language: String) -> Result<(), String> {
    with_shell(shell.inner().clone(), move |pos| {
        pos.set_language(&language)
    })
    .await
}

/// The store's promo codes, active or not, applied offline (PRM-2, Q-129).
#[tauri::command]
async fn promo_codes(shell: tauri::State<'_, Shell>) -> Result<Vec<PromoCode>, String> {
    with_shell(shell.inner().clone(), |pos| pos.promo_codes()).await
}

/// The signed-in user's own name and photo, online and checked with their PIN (PRM-1, Q-131).
#[tauri::command]
async fn update_profile(
    shell: tauri::State<'_, Shell>,
    name: String,
    photo: Option<String>,
    pin: String,
) -> Result<Cashier, String> {
    through_server(shell.inner().clone(), move |shell| {
        crate::update_profile_shared(shell, &name, photo.as_deref(), &pin)
    })
    .await
}

/// No receipt printer on this platform; sales are still saved.
#[cfg(not(windows))]
struct NoPrinter;

#[cfg(not(windows))]
impl Printer for NoPrinter {
    fn print(&self, _escpos: &[u8]) -> Result<(), String> {
        Err("receipt printing needs Windows".to_string())
    }
}

fn printer() -> Box<dyn Printer> {
    #[cfg(windows)]
    {
        Box::new(crate::printer::WindowsPrinter {
            printer_name: std::env::var("PHARMICA_PRINTER")
                .unwrap_or_else(|_| "POS-80".to_string()),
        })
    }
    #[cfg(not(windows))]
    {
        Box::new(NoPrinter)
    }
}

/// The sync API base, e.g. `https://example.com/api/v1`: the computer's own `PHARMICA_API_URL` when
/// it is set, else the address the app was built with (`PHARMICA_BUILD_API_URL`), else empty.
fn api_address(own_setting: Option<String>, built_in: Option<&str>) -> String {
    own_setting
        .filter(|address| !address.trim().is_empty())
        .unwrap_or_else(|| built_in.unwrap_or_default().to_string())
}

/// Starts the shell.
pub fn run() {
    let context: tauri::Context<tauri::Wry> = tauri::generate_context!();
    #[cfg(windows)]
    let _open = crate::only_copy::only_copy(&context.config().identifier);
    tauri::Builder::default()
        .plugin(tauri_plugin_dialog::init())
        .setup(|app| {
            let dir = app.path().app_data_dir()?;
            std::fs::create_dir_all(&dir)?;
            let api = api_address(
                std::env::var("PHARMICA_API_URL").ok(),
                option_env!("PHARMICA_BUILD_API_URL"),
            );
            let pos = Pos::open(
                &dir.join("pos.db"),
                Box::new(SystemKeyStore::new(KEY_SERVICE)),
                printer(),
                Box::new(HttpTransport::new(&api)?),
            )
            .map_err(|e| e.to_string())?;
            app.manage::<Shell>(Arc::new(Mutex::new(pos)));
            Ok(())
        })
        .invoke_handler(tauri::generate_handler![
            catalog,
            batches_for_pick,
            complete_sale,
            bills,
            reprint,
            bill_detail,
            shift_summary,
            medicines_on_screen,
            set_medicines_on_screen,
            today_sales,
            lock,
            current_user_id,
            search_customers,
            create_customer,
            record_payout,
            customer_rows,
            record_khata_payment,
            open_shift,
            current_shift,
            close_shift,
            open_shift_confirmed,
            check_clock,
            register,
            sync,
            identity,
            tick,
            touch,
            is_locked,
            cashiers,
            unlock,
            confirm_dispenser,
            substitutes,
            confirm_substitute,
            search_prescribers,
            status,
            may_change_settings,
            set_journal_folder,
            language,
            set_language,
            promo_codes,
            update_profile,
            find_bill,
            offline_refund_left,
            return_window_days,
            record_return,
            record_return_without_bill,
            reverse_sale,
            request_approval
        ])
        .run(context)
        .expect("error while running the PharmicaPro shell");
}

#[cfg(test)]
#[allow(non_snake_case)]
mod tests {
    use super::api_address;

    #[test]
    fn test_SYN_7_a_counter_uses_the_address_its_installer_was_built_with() {
        let built_in = Some("https://pos.example.com/api/v1");
        let address = |own: Option<&str>| api_address(own.map(str::to_string), built_in);

        assert_eq!(address(None), "https://pos.example.com/api/v1");
        // A setting left empty is no setting.
        assert_eq!(address(Some("")), "https://pos.example.com/api/v1");
        assert_eq!(address(Some("  ")), "https://pos.example.com/api/v1");
        assert_eq!(
            address(Some("http://127.0.0.1:8080/api/v1")),
            "http://127.0.0.1:8080/api/v1"
        );
        assert_eq!(api_address(None, None), "");
        assert_eq!(api_address(None, Some("")), "");
    }
}
