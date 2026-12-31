import React, { useEffect, useRef, useState } from "react";
import { useLocation, useNavigate, Link } from "react-router-dom";
import MainLayout from "../layouts/MainLayout";
import {
  createCashAndCarryZohoPaymentSession,
  orderSubmit,
  verifyCashAndCarryZohoPayment,
} from "../api/apiRequest";
import cartllink1 from "../assets/icons/cartllink1a.svg";
import cartllink2 from "../assets/icons/cartllink2a.svg";
import cartllink3 from "../assets/icons/cartllink3.svg";
import cartllink4 from "../assets/icons/cartllink4b.svg";
import CartSummary from "../components/CartSummary.jsx";

const CashAndCarryPayment = () => {
  const navigate = useNavigate();
  const location = useLocation();
  const [processing, setProcessing] = useState(false);
  const [error, setError] = useState("");
  const [paymentAmount, setPaymentAmount] = useState(null);
  const handledSession = useRef(null);

  const verifyAndSubmit = async (paymentsSessionId) => {
    try {
      await verifyCashAndCarryZohoPayment(paymentsSessionId);
      const response = await orderSubmit();
      const result = response?.res !== undefined ? response : await response.json?.();
      if (!result?.res) {
        throw new Error(result?.msg || "Payment was verified, but the order could not be submitted.");
      }
      navigate("/cash-and-carry-order-summary", { state: { orderRes: result } });
    } catch (requestError) {
      setError(requestError?.message || "Unable to verify payment or submit the order.");
      setProcessing(false);
    }
  };

  useEffect(() => {
    const paymentsSessionId = new URLSearchParams(location.search).get("payments_session_id");
    if (!paymentsSessionId || handledSession.current === paymentsSessionId) return;
    handledSession.current = paymentsSessionId;
    setError("");
    setProcessing(true);
    verifyAndSubmit(paymentsSessionId);
  }, [location.search]);

  const startPayment = async () => {
    if (processing) return;
    setProcessing(true);
    setError("");
    try {
      const result = await createCashAndCarryZohoPaymentSession();
      setPaymentAmount(result?.data?.amount ?? null);
      window.location.assign(result.data.checkout_url);
    } catch (requestError) {
      setError(requestError?.message || "Unable to start Zoho payment.");
      setProcessing(false);
    }
  };

  return (
    <div className="CartBody ConfirmationBody">
      <MainLayout>
        <div className="cart-panel-box">
          <div className="cart-wrapper">
            <div className="cart-left">
              <div className="cart-left-lft">
                <div className="cartLink">
                  <Link to="/cart" className="active"><img src={cartllink1} alt="" /> Shopping Cart</Link>
                  <Link to="/company" className="active"><img src={cartllink2} alt="" /> Shipping Company</Link>
                  <Link className="active"><img src={cartllink3} alt="" /> Payment</Link>
                  <Link className="deactive"><img src={cartllink4} alt="" /> Order Summary</Link>
                </div>
              </div>
              <div className="cart-left-rgt">
                <div className="payment-methods">
                  <h2>Payment Type</h2>
                  <div className="payment-methods-inner">
                    <div className="payment-methods-inner-lft">
                      <h5>Complete your Cash &amp; Carry payment</h5>
                      <p>Pay securely through Zoho Payments. After Zoho confirms your payment, your order will be submitted automatically.</p>
                      {paymentAmount !== null && <p><strong>Amount due: ₹{Number(paymentAmount).toLocaleString("en-IN", { minimumFractionDigits: 2, maximumFractionDigits: 2 })}</strong></p>}
                      {error && <p role="alert" className="text-danger">{error}</p>}
                      <button type="button" className="checkout-btn" onClick={startPayment} disabled={processing}>
                        {processing ? "Verifying payment..." : "Pay securely with Zoho"}
                      </button>
                    </div>
                    <div className="payment-methods-inner-rgt">
                      <h5>Payment information</h5>
                      <p>UPI, card, and net banking are available through Zoho’s secure checkout.</p>
                    </div>
                  </div>
                </div>
              </div>
            </div>
            <CartSummary hideCheckoutButton />
          </div>
        </div>
      </MainLayout>
    </div>
  );
};

export default CashAndCarryPayment;
