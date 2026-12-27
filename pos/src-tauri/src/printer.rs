//! Receipt printing (SYN-2): raw ESC/POS bytes to the counter's printer. On Windows the bytes
//! go to the spooler as a RAW job (winspool); tests use a recording double.

/// Prints one receipt; `Err` means it did not print (paper out, offline, jammed).
pub trait Printer: Send + Sync {
    fn print(&self, escpos: &[u8]) -> Result<(), String>;
}

/// One printed line of the receipt.
pub struct ReceiptLine {
    pub name: String,
    pub quantity_base_units: i64,
    pub amount_paisa: i64,
    /// The batch sold, when known, as `(number, expiry YYYY-MM-DD)`: printed under the line so a
    /// wrong pick is visible to the customer (SAF-1, Q-190).
    pub batch: Option<(String, String)>,
}

/// What the receipt shows. The date is the shift's business date, which is the date the cashier
/// confirmed when the PC clock looked wrong (SYN-8); the time is the PC clock's.
pub struct Receipt {
    pub receipt_number: String,
    pub business_date: String,
    /// `HH:MM`, local.
    pub time: String,
    pub lines: Vec<ReceiptLine>,
    /// The whole bill discount (PRM-2, Q-127), the promo included; printed only when there is one.
    pub discount_paisa: i64,
    /// Cash rounding (ACC-4, Q-268), 0 or less; printed only when there is any.
    pub rounding_paisa: i64,
    pub total_paisa: i64,
    /// The name printed on this bill (ACC-1, Q-128), when the sale carries one.
    pub bill_name: Option<String>,
    /// The promo code applied to this bill (PRM-2, Q-129), when there is one.
    pub promo_code: Option<String>,
}

/// Rupees with two decimals from integer paisa, without floating point.
pub fn rupees(paisa: i64) -> String {
    let sign = if paisa < 0 { "-" } else { "" };
    let abs = paisa.unsigned_abs();
    format!("{sign}Rs {}.{:02}", abs / 100, abs % 100)
}

/// ESC/POS bytes for an 80 mm printer: initialise, text, kick the cash drawer (a new sale only, not a reprint), cut.
pub fn escpos(receipt: &Receipt, kick_drawer: bool) -> Vec<u8> {
    let mut out = Vec::new();
    out.extend_from_slice(b"\x1b@"); // initialise
    out.extend_from_slice(b"\x1ba\x01"); // centre
    out.extend_from_slice(receipt.receipt_number.as_bytes());
    out.push(b'\n');
    out.extend_from_slice(format!("{} {}", receipt.business_date, receipt.time).as_bytes());
    out.push(b'\n');
    out.extend_from_slice(b"\x1ba\x00"); // left
    if let Some(name) = &receipt.bill_name {
        out.extend_from_slice(format!("Name: {}\n", ascii(name)).as_bytes());
    }
    for line in &receipt.lines {
        let text = format!(
            "{} x{}  {}\n",
            ascii(&line.name),
            line.quantity_base_units,
            rupees(line.amount_paisa)
        );
        out.extend_from_slice(text.as_bytes());
        if let Some((number, expiry)) = &line.batch {
            let month = format!(
                "{}/{}",
                expiry.get(5..7).unwrap_or_default(),
                expiry.get(0..4).unwrap_or_default()
            );
            out.extend_from_slice(format!("  Batch {} Exp {month}\n", ascii(number)).as_bytes());
        }
    }
    if receipt.discount_paisa > 0 {
        out.extend_from_slice(
            format!("DISCOUNT  -{}\n", rupees(receipt.discount_paisa)).as_bytes(),
        );
    }
    if let Some(code) = &receipt.promo_code {
        out.extend_from_slice(format!("PROMO {}\n", ascii(code)).as_bytes());
    }
    if receipt.rounding_paisa != 0 {
        out.extend_from_slice(format!("ROUNDING  {}\n", rupees(receipt.rounding_paisa)).as_bytes());
    }
    out.extend_from_slice(format!("TOTAL  {}\n\n\n", rupees(receipt.total_paisa)).as_bytes());
    if kick_drawer {
        out.extend_from_slice(b"\x1bp\x00\x19\xfa"); // cash drawer kick, pin 2
    }
    out.extend_from_slice(b"\x1dV\x42\x00"); // feed and cut
    out
}

/// The shift summary printed when a shift closes (SYN-6, Q-146): opening float, takings by
/// payment method, pay-outs, expected cash, counted cash and the variance.
pub struct ShiftSummary {
    pub business_date: String,
    /// `HH:MM`, local, when the shift closed.
    pub time: String,
    pub opening_float_paisa: i64,
    /// (method, amount) in the order the shell keeps them.
    pub takings: Vec<(String, i64)>,
    pub sale_count: i64,
    pub payout_total_paisa: i64,
    /// Khata payments taken in the shift (Q-158): how many, and (method, amount).
    pub khata_payment_count: i64,
    pub khata_payments: Vec<(String, i64)>,
    /// Cash paid back by refunds, and what refunds took off khata (Q-162).
    pub refund_total_paisa: i64,
    pub khata_refund_total_paisa: i64,
    pub expected_cash_paisa: i64,
    pub counted_cash_paisa: i64,
    pub variance_paisa: i64,
}

/// A payment method as the counter labels it.
fn method_label(method: &str) -> String {
    match method {
        "cash" => "Cash".into(),
        "card" => "Card".into(),
        "jazzcash" => "JazzCash".into(),
        "easypaisa" => "Easypaisa".into(),
        "raast" => "Raast".into(),
        "udhaar" => "Udhaar".into(),
        other => ascii(other),
    }
}

/// ESC/POS bytes for the shift summary: initialise, heading, the figures, cut (no drawer kick).
pub fn shift_summary_escpos(summary: &ShiftSummary) -> Vec<u8> {
    let mut out = Vec::new();
    out.extend_from_slice(b"\x1b@"); // initialise
    out.extend_from_slice(b"\x1ba\x01"); // centre
    out.extend_from_slice(b"SHIFT SUMMARY\n");
    out.extend_from_slice(format!("{} {}\n", summary.business_date, summary.time).as_bytes());
    out.extend_from_slice(b"\x1ba\x00"); // left
    let mut lines = vec![
        format!("Opening float  {}", rupees(summary.opening_float_paisa)),
        format!("Takings ({} bills)", summary.sale_count),
    ];
    for (method, amount) in &summary.takings {
        lines.push(format!("  {}  {}", method_label(method), rupees(*amount)));
    }
    if summary.khata_payment_count > 0 {
        lines.push(format!("Khata payments ({})", summary.khata_payment_count));
        for (method, amount) in &summary.khata_payments {
            lines.push(format!("  {}  {}", method_label(method), rupees(*amount)));
        }
    }
    lines.push(format!("Pay-outs  {}", rupees(summary.payout_total_paisa)));
    if summary.refund_total_paisa > 0 || summary.khata_refund_total_paisa > 0 {
        lines.push(format!("Refunds  {}", rupees(summary.refund_total_paisa)));
        lines.push(format!(
            "  Off khata  {}",
            rupees(summary.khata_refund_total_paisa)
        ));
    }
    lines.push(format!(
        "Expected cash  {}",
        rupees(summary.expected_cash_paisa)
    ));
    lines.push(format!(
        "Counted cash  {}",
        rupees(summary.counted_cash_paisa)
    ));
    lines.push(format!("Variance  {}", rupees(summary.variance_paisa)));
    for line in lines {
        out.extend_from_slice(line.as_bytes());
        out.push(b'\n');
    }
    out.extend_from_slice(b"\n\n\x1dV\x42\x00"); // feed and cut
    out
}

/// What a khata payment receipt shows (Q-158): in English, like every receipt (Q-130).
pub struct KhataPaymentReceipt {
    pub store_name: Option<String>,
    pub receipt_number: String,
    pub business_date: String,
    /// `HH:MM`, local.
    pub time: String,
    pub customer_name: String,
    pub phone: Option<String>,
    pub amount_paisa: i64,
    pub method: String,
    pub reference: Option<String>,
    /// The khata balance as the counter shows it after the payment.
    pub balance_after_paisa: i64,
    pub cashier_name: Option<String>,
}

/// ESC/POS bytes for a khata payment receipt; the cash drawer opens for a cash payment.
pub fn khata_payment_escpos(receipt: &KhataPaymentReceipt, kick_drawer: bool) -> Vec<u8> {
    let mut out = Vec::new();
    out.extend_from_slice(b"\x1b@"); // initialise
    out.extend_from_slice(b"\x1ba\x01"); // centre
    if let Some(store) = &receipt.store_name {
        out.extend_from_slice(format!("{}\n", ascii(store)).as_bytes());
    }
    out.extend_from_slice(b"KHATA PAYMENT\n");
    out.extend_from_slice(format!("{}\n", receipt.receipt_number).as_bytes());
    out.extend_from_slice(format!("{} {}\n", receipt.business_date, receipt.time).as_bytes());
    out.extend_from_slice(b"\x1ba\x00"); // left
    let mut lines = vec![format!("Customer: {}", ascii(&receipt.customer_name))];
    if let Some(phone) = &receipt.phone {
        lines.push(format!("Phone: {}", ascii(phone)));
    }
    lines.push(format!("PAID  {}", rupees(receipt.amount_paisa)));
    match &receipt.reference {
        Some(reference) => lines.push(format!(
            "Paid by: {} ({})",
            method_label(&receipt.method),
            ascii(reference)
        )),
        None => lines.push(format!("Paid by: {}", method_label(&receipt.method))),
    }
    lines.push(format!(
        "Khata balance now  {}",
        rupees(receipt.balance_after_paisa)
    ));
    if let Some(cashier) = &receipt.cashier_name {
        lines.push(format!("Cashier: {}", ascii(&person(cashier))));
    }
    for line in lines {
        out.extend_from_slice(line.as_bytes());
        out.push(b'\n');
    }
    out.extend_from_slice(b"\n\n");
    if kick_drawer {
        out.extend_from_slice(b"\x1bp\x00\x19\xfa"); // cash drawer kick, pin 2
    }
    out.extend_from_slice(b"\x1dV\x42\x00"); // feed and cut
    out
}

/// The name on a slip (PRM-1): a user with no display name comes as their email, shown as the
/// part before "@", tidied up like the counter's screens.
fn person(name: &str) -> String {
    let Some((local, _)) = name.split_once('@') else {
        return name.trim().to_string();
    };
    local
        .split(['.', '_', '-'])
        .filter(|word| !word.is_empty())
        .map(|word| {
            let mut letters = word.chars();
            let first = letters.next().map(|c| c.to_uppercase().to_string());
            first.unwrap_or_default() + letters.as_str()
        })
        .collect::<Vec<_>>()
        .join(" ")
}

/// What a refund slip shows (RET-1, RET-3; Q-162): a return, an exchange, a void or a
/// cancellation, in English like every receipt (Q-130).
pub struct RefundSlip {
    pub store_name: Option<String>,
    /// "RETURN", "EXCHANGE", "VOID" or "CANCELLED".
    pub title: String,
    pub receipt_number: String,
    pub business_date: String,
    /// `HH:MM`, local.
    pub time: String,
    /// The bill returned against; None for a return without a bill.
    pub original_receipt: Option<String>,
    /// Lines given back: name, base units, refund.
    pub returned: Vec<ReceiptLine>,
    /// Exchange only: the new lines given.
    pub new_lines: Vec<ReceiptLine>,
    /// What came off the customer's khata.
    pub khata_refund_paisa: i64,
    /// Cash paid back.
    pub cash_refund_paisa: i64,
    /// Exchange only: what the customer paid on top.
    pub collected_paisa: i64,
    pub cashier_name: Option<String>,
}

/// ESC/POS bytes for a refund slip; the cash drawer opens when cash moves.
pub fn refund_escpos(slip: &RefundSlip, kick_drawer: bool) -> Vec<u8> {
    let mut out = Vec::new();
    out.extend_from_slice(b"\x1b@"); // initialise
    out.extend_from_slice(b"\x1ba\x01"); // centre
    if let Some(store) = &slip.store_name {
        out.extend_from_slice(format!("{}\n", ascii(store)).as_bytes());
    }
    out.extend_from_slice(format!("{} - REFUND\n", ascii(&slip.title)).as_bytes());
    out.extend_from_slice(format!("{}\n", slip.receipt_number).as_bytes());
    out.extend_from_slice(format!("{} {}\n", slip.business_date, slip.time).as_bytes());
    out.extend_from_slice(b"\x1ba\x00"); // left
    let mut lines = Vec::new();
    match &slip.original_receipt {
        Some(original) => lines.push(format!("Bill: {}", ascii(original))),
        None => lines.push("No bill".to_string()),
    }
    for line in &slip.returned {
        lines.push(format!(
            "{} x{}  -{}",
            ascii(&line.name),
            line.quantity_base_units,
            rupees(line.amount_paisa)
        ));
    }
    for line in &slip.new_lines {
        lines.push(format!(
            "{} x{}  {}",
            ascii(&line.name),
            line.quantity_base_units,
            rupees(line.amount_paisa)
        ));
    }
    if slip.khata_refund_paisa > 0 {
        lines.push(format!("Off khata  {}", rupees(slip.khata_refund_paisa)));
    }
    if slip.cash_refund_paisa > 0 {
        lines.push(format!("Cash back  {}", rupees(slip.cash_refund_paisa)));
    }
    if slip.collected_paisa > 0 {
        lines.push(format!("Paid  {}", rupees(slip.collected_paisa)));
    }
    if let Some(cashier) = &slip.cashier_name {
        lines.push(format!("Cashier: {}", ascii(&person(cashier))));
    }
    for line in lines {
        out.extend_from_slice(line.as_bytes());
        out.push(b'\n');
    }
    out.extend_from_slice(b"\n\n");
    if kick_drawer {
        out.extend_from_slice(b"\x1bp\x00\x19\xfa"); // cash drawer kick, pin 2
    }
    out.extend_from_slice(b"\x1dV\x42\x00"); // feed and cut
    out
}

fn ascii(text: &str) -> String {
    text.chars()
        .map(|c| {
            if c.is_ascii() && !c.is_ascii_control() {
                c
            } else {
                '?'
            }
        })
        .collect()
}

/// Sends the bytes to a named Windows printer as a RAW spooler job.
#[cfg(windows)]
pub struct WindowsPrinter {
    pub printer_name: String,
}

#[cfg(windows)]
impl Printer for WindowsPrinter {
    fn print(&self, escpos: &[u8]) -> Result<(), String> {
        use windows::core::{PCWSTR, PWSTR};
        use windows::Win32::Graphics::Printing::{
            ClosePrinter, EndDocPrinter, EndPagePrinter, OpenPrinterW, StartDocPrinterW,
            StartPagePrinter, WritePrinter, DOC_INFO_1W, PRINTER_HANDLE,
        };

        fn wide(text: &str) -> Vec<u16> {
            text.encode_utf16().chain(std::iter::once(0)).collect()
        }

        let name = wide(&self.printer_name);
        let mut doc_name = wide("PharmicaPro receipt");
        let mut datatype = wide("RAW");
        let mut handle = PRINTER_HANDLE::default();
        unsafe {
            OpenPrinterW(PCWSTR(name.as_ptr()), &mut handle, None).map_err(|e| e.to_string())?;
            let info = DOC_INFO_1W {
                pDocName: PWSTR(doc_name.as_mut_ptr()),
                pOutputFile: PWSTR::null(),
                pDatatype: PWSTR(datatype.as_mut_ptr()),
            };
            let result = (|| {
                if StartDocPrinterW(handle, 1, &info) == 0 {
                    return Err("StartDocPrinter failed".to_string());
                }
                let page = StartPagePrinter(handle).as_bool();
                let mut written = 0u32;
                let ok = page
                    && WritePrinter(
                        handle,
                        escpos.as_ptr() as *const _,
                        escpos.len() as u32,
                        &mut written,
                    )
                    .as_bool();
                if page {
                    let _ = EndPagePrinter(handle);
                }
                let _ = EndDocPrinter(handle);
                if !ok || written as usize != escpos.len() {
                    return Err("WritePrinter failed".to_string());
                }
                Ok(())
            })();
            let _ = ClosePrinter(handle);
            result
        }
    }
}

#[cfg(test)]
#[allow(non_snake_case)]
mod tests {
    use super::person;

    #[test]
    fn test_PRM_1_a_slip_names_people_not_emails() {
        assert_eq!(person("sana.malik@acme.example"), "Sana Malik");
        assert_eq!(person(" Sana Malik "), "Sana Malik");
    }
}
