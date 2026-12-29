import React, { useState } from "react";
import { useLocation, useNavigate, Link } from "react-router-dom";
import MainLayout from "../layouts/MainLayout";
import { orderSubmit, cart } from "../api/apiRequest";
import cartllink1 from "../assets/icons/cartllink1a.svg";
import cartllink2 from "../assets/icons/cartllink2a.svg";
import cartllink3 from "../assets/icons/cartllink3.svg";
import cartllink4 from "../assets/icons/cartllink4b.svg";

const CashAndCarryPayment = () => {
  const navigate = useNavigate();
  const location = useLocation();
  const [submitting, setSubmitting] = useState(false);

  const handlePaymentSuccess = async () => {
    if (submitting) return;
    setSubmitting(true);
    try {
      let response = await orderSubmit();
      let result = response?.res !== undefined ? response : await response.json?.();
      // Refresh the cart once and retry when the first request sees a stale
      // empty-cart state. This also avoids treating a temporary sync delay as
      // a failed payment.
      if (!result?.res && /empty|already been submitted/i.test(String(result?.msg || ""))) {
        const latestCart = await cart();
        if (latestCart?.res && Array.isArray(latestCart.cart_item) && latestCart.cart_item.length > 0) {
          response = await orderSubmit();
          result = response?.res !== undefined ? response : await response.json?.();
        }
      }
      if (!result?.res) {
        window.alert(result?.msg || "Unable to submit the order.");
        return;
      }
      navigate("/cash-and-carry-order-summary", { state: { orderRes: result } });
    } catch (error) {
      window.alert(error?.message || "Unable to submit the order.");
    } finally {
      setSubmitting(false);
    }
  };

  return <div className="CartBody ConfirmationBody"><MainLayout><div className="cart-panel-box"><div className="cart-wrapper"><div className="cart-left"><div className="cart-left-lft"><div className="cartLink">
    <Link to="/cart" className="active"><img src={cartllink1} alt="MenuIcon" /> Shopping Cart</Link>
    <Link to="/company" className="active"><img src={cartllink2} alt="MenuIcon" /> Shipping Company</Link>
    <Link><img src={cartllink3} alt="MenuIcon" /> Payment</Link>
    <Link className="deactive"><img src={cartllink4} alt="MenuIcon" /> Order Summary</Link>
  </div></div><div className="cart-left-rgt"><div className="payment-methods"><h2>Payment Type</h2><div className="payment-methods-inner"><div className="payment-methods-inner-lft"><h5>Complete your Cash & Carry payment</h5><p>After payment is successful, your order will be submitted and the order summary will be displayed.</p><button type="button" className="checkout-btn" onClick={handlePaymentSuccess} disabled={submitting}>{submitting ? "Submitting order..." : "Payment Successful"}</button></div><div className="payment-methods-inner-rgt"><h5>Payment information</h5><p>Cash & Carry payment confirmation</p></div></div></div></div></div></div></div></MainLayout></div>;
};

export default CashAndCarryPayment;
