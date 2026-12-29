import React from "react";
import { useLocation, Link } from "react-router-dom";
import MainLayout from "../layouts/MainLayout";
import cartllink1 from "../assets/icons/cartllink1a.svg";
import cartllink2 from "../assets/icons/cartllink2a.svg";
import cartllink3 from "../assets/icons/cartllink3.svg";
import cartllink4 from "../assets/icons/cartllink4a.svg";

const CashAndCarryOrderSummary = () => {
  const { state } = useLocation();
  const order = state?.orderRes?.order_data || {};
  const lines = order.order_details || [];
  return <div className="CartBody ConfirmationBody"><MainLayout><div className="cart-panel-box"><div className="cart-wrapper"><div className="cart-left"><div className="cart-left-lft"><div className="cartLink"><Link to="/cart"><img src={cartllink1} alt="MenuIcon" /> Shopping Cart</Link><Link to="/company"><img src={cartllink2} alt="MenuIcon" /> Shipping Company</Link><Link to="/cash-and-carry-payment"><img src={cartllink3} alt="MenuIcon" /> Payment</Link><Link className="active"><img src={cartllink4} alt="MenuIcon" /> Order Summary</Link></div></div><div className="cart-left-rgt"><div className="payment-container"><h2>Order Summary</h2><p>Order Code: {state?.orderRes?.order_code || order.code || "-"}</p><table className="order-table"><thead><tr><th>Product</th><th>Quantity</th><th>Price</th></tr></thead><tbody>{lines.map((line, index) => <tr key={line.id || index}><td>{line.product?.name || line.product_name || "-"}</td><td>{line.quantity || 0}</td><td>₹{Number(line.price || 0).toFixed(2)}</td></tr>)}</tbody><tfoot><tr><td colSpan="2"><strong>Total</strong></td><td><strong>₹{Number(order.grand_total || 0).toFixed(2)}</strong></td></tr></tfoot></table></div></div></div></div></div></MainLayout></div>;
};
export default CashAndCarryOrderSummary;
