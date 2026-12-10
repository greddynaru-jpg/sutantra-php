/**
 * Printable HTML preview of a Bulk Order invoice.
 *
 * The same canonical payload that feeds the PDF is rendered here, so the screen
 * preview and the downloaded document cannot disagree. Seller details come from
 * the values saved with the order, never from hardcoded PDF text.
 */
export default function BulkOrderInvoiceDocument({ invoice }) {
  if (!invoice) return null;

  const seller = invoice.seller || {};
  const billTo = invoice.billTo || {};
  const items = invoice.items || [];
  const summary = invoice.summary || {};
  const sellerAddress = (seller.addressLines || [])
    .map((line) => String(line).trim().replace(/,$/, ""))
    .filter(Boolean)
    .join(", ");
  const billingAddressLines = billTo.addressLines || [];

  return (
    <article className="bo-invoice" aria-label="Bulk order invoice preview">
      <header className="bo-invoice-header">
        <div className="bo-invoice-seller-block">
          <div className="bo-invoice-seller">{seller.name}</div>
          <address className="bo-invoice-seller-address">
            <div>{sellerAddress || "—"}</div>
          </address>
          <div className="bo-invoice-meta-line">FSSAI Registration No: {seller.fssai}</div>
          <div className="bo-invoice-meta-line">Udyam Registration No: {seller.udyam}</div>
          {seller.phone ? <div className="bo-invoice-meta-line">Phone: {seller.phone}</div> : null}
        </div>

        <div className="bo-invoice-title">
          <div className="bo-invoice-title-text">INVOICE</div>
          <dl>
            <div>
              <dt>Invoice No</dt>
              <dd>{invoice.invoiceNumber}</dd>
            </div>
            <div>
              <dt>Invoice Date</dt>
              <dd>{invoice.invoiceDate}</dd>
            </div>
            <div>
              <dt>Order Date</dt>
              <dd>{invoice.orderDate}</dd>
            </div>
          </dl>
        </div>
      </header>

      <section className="bo-invoice-parties">
        <div className="bo-invoice-label">Billed To</div>
        <div className="bo-invoice-company">{billTo.company}</div>
        <div className="bo-invoice-label">Billing Address</div>
        <address className="bo-invoice-address">
          {billingAddressLines.length > 0 ? (
            billingAddressLines.map((line, index) => <div key={index}>{line}</div>)
          ) : (
            <div>—</div>
          )}
        </address>
      </section>

      <table className="bo-invoice-table">
        <thead>
          <tr>
            <th scope="col">S.No</th>
            <th scope="col">Item Description</th>
            <th scope="col" className="num">Qty</th>
            <th scope="col" className="num">Rate</th>
            <th scope="col" className="num">Amount</th>
          </tr>
        </thead>
        <tbody>
          {items.map((item) => (
            <tr key={item.serial}>
              <td>{item.serial}</td>
              <td>{item.description}</td>
              <td className="num">{item.quantity}</td>
              <td className="num">{item.rate}</td>
              <td className="num">{item.amount}</td>
            </tr>
          ))}
        </tbody>
      </table>

      <div className="bo-invoice-summary">
        <div className="row">
          <span>Item Subtotal</span>
          <strong>{summary.subtotal}</strong>
        </div>
        <div className="row">
          <span>Delivery Charges</span>
          <strong>{summary.deliveryCharges}</strong>
        </div>
        <div className="row total">
          <span>Grand Total</span>
          <strong>{summary.grandTotal}</strong>
        </div>
      </div>

      <footer className="bo-invoice-footer">
        This is a computer-generated invoice. Thank you for your business.
      </footer>
    </article>
  );
}
