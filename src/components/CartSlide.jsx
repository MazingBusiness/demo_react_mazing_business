import { useState, useEffect, useRef, useMemo } from "react";
import { FiX } from "react-icons/fi";
import { FiTrash2 } from "react-icons/fi";
import { FiInfo } from "react-icons/fi";
import { MdArrowBackIos } from "react-icons/md";
import { BsCloudArrowDownFill } from "react-icons/bs";
import { BiSolidCart } from "react-icons/bi";

import SaveLatericon from "../assets/icons/SaveLatericon.svg";
import SaveLatericon1 from "../assets/icons/SaveLatericon1.svg";
import Deleteicon from "../assets/icons/Deleteicon.svg";
import noImage from "../assets/images/no-image.png";
import fastDeliveryIcon from "../assets/icons/fast-delivery.svg";
import warrantyIcon from "../assets/icons/warranty.jpeg";

import OfferModal from "../components/OfferModal.jsx";
import { useNavigate } from "react-router-dom";
import { getLoggedInUser, isCashAndCarryBigUser } from "../utils/authUtils";

import Swal from "sweetalert2";

import {
  cart,
  updateQuantity,
  saveForLater,
  moveToCart,
  saveAllNoCreditItems,
  moveAllNoCreditItems,
  moveToCartAllSelectedItems,
  saveForLaterAllSelectedItems,
  deleteFromSaveForLaterItem,
  removeOffer,
  statementDownload,
  updateProductQty,
  updateCartItemPrice,
  updateCartItemPriceWithSuperPrice,
  applyMCoin,
  getMCoin,
  removeMCoin,
  getAvailableMCoin,
} from "../api/apiRequest";

// ✅ helper: read staff id safely from localStorage
function getStoredStaffId() {
  const raw = localStorage.getItem("mazingBusinessStaffId");
  if (!raw) return "";

  let val = "";
  try {
    val = JSON.parse(raw); // if stored using JSON.stringify(...)
  } catch {
    val = raw;
  }

  const decoded = safeBase64Decode(val);

  // if decode succeeded return decoded, else return original string
  return decoded ? String(decoded) : String(val || "");
}

function getStoredStaffUserTitle() {
  const raw = localStorage.getItem("mazingBusinessStaffUserTitle");
  if (!raw) return "";

  try {
    const parsed = JSON.parse(raw);
    return String(parsed || "");
  } catch {
    return String(raw || "").replace(/^"|"$/g, "");
  }
}

function safeBase64Decode(input) {
  if (!input) return "";

  try {
    // remove quotes if any
    const s = String(input).trim().replace(/^"|"$/g, "");

    // handle base64url (sometimes "-" "_" instead of "+" "/")
    const b64 = s.replace(/-/g, "+").replace(/_/g, "/");

    // add missing padding
    const padded = b64.padEnd(b64.length + (4 - (b64.length % 4)) % 4, "=");

    return atob(padded);
  } catch (e) {
    // not valid base64 or decode failed
    return "";
  }
}

/** ✅ helpers (no hooks here) */
const renderWarrantyTag = (product) => {
  if (!product?.is_warranty) return null;
  return (
    <div className="delivery">
      <img
        src={warrantyIcon}
        alt="Warranty"
        loading="lazy"
        className="cart-warranty-icon"
      />
    </div>
  );
};

const fastDeliveryTag = (product) => {
  if (Number(product?.fast_delivery_tag) !== 1) return null;
  return (
    <div className="delivery">
      <img
        src={fastDeliveryIcon}
        alt="Fast Delivery"
        loading="lazy"
        onError={(e) => {
          e.currentTarget.classList.add("is-hidden");
        }}
      />
    </div>
  );
};

const getProductImage = (product) => {
  const url = product?.images?.[0]?.file_name;
  if (!url) return noImage;
  if (String(url).startsWith("http")) return url;
  const BACKEND = process.env.REACT_APP_BACKEND_URL || "https://mazingbusiness.com";
  return `${BACKEND}/${String(url).replace(/^\/+/, "")}`;
};

const twoDecimal = (value) => {
  const numeric = Number(String(value ?? 0).replace(/,/g, ""));
  return Number.isFinite(numeric) ? numeric.toFixed(2) : "0.00";
};

const parseMoney = (value) => {
  const numeric = Number(String(value ?? "").replace(/[^0-9.]/g, ""));
  return Number.isFinite(numeric) ? numeric : 0;
};

const handleApply = async (offerId) => {
    try {
      const res = await applyOffer(offerId); // or applyOffer({ offer_id: offerId })
      const json = await res.json(); // ✅ must read response body
      console.log("apply-offer json:", json);
      if (json?.res === false) {
        alert(json?.msg || "Offer apply failed");
        return;
      }else{
        alert(json?.msg || "Offer applied.");
      }
      onClose?.();
      // ✅ refresh cart
      await onApplied?.(); // call your cart refresh function
    } catch (e) {
      console.error(e);
      alert(e?.message || "Something went wrong");
    }
};

const getUserDiscountPrice = (item) =>
  parseMoney(
    item?.normal_price ??
      item?.user_discount_price ??
      item?.product?.discount_price ??
      item?.product?.unit_price
  );

const getSuperPrice = (item) =>
  parseMoney(item?.super_price ?? item?.product?.super_price);

const getSuperPriceMinQty = (item) => {
  const superPrice = getSuperPrice(item);
  return superPrice > 0 ? Math.ceil(25000 / superPrice) : 0;
};

const isActiveGoldUser = (user) =>
  user?.is_active_gold_user === true ||
  Number(user?.is_active_gold_user ?? user?.authorisation?.is_active_gold_user) === 1;

const getGoldMinimumQuantity = (item) => {
  const configuredQuantity = Math.ceil(
    Number(item?.quantity_per_carton ?? item?.product?.quantity_per_carton ?? 0)
  );
  if (configuredQuantity > 0) return configuredQuantity;

  const superPrice = getSuperPrice(item);
  return superPrice > 0 ? Math.ceil(10000 / superPrice) : 0;
};

const shouldDisableQuantityForSuperPrice = (item, canUpdateSuperPrice) => {
  if (!canUpdateSuperPrice) return false;

  const price = parseMoney(item?.price);
  const normalPrice = getUserDiscountPrice(item);
  const superPrice = getSuperPrice(item);

  if (price <= 0 || normalPrice <= 0) return false;

  if (superPrice > 0 && price < superPrice) return false;

  return price < normalPrice;
};

const CartSlide = ({ isCartVisible, toggleCart }) => {
  const loggedInUser = getLoggedInUser();
  const customer = loggedInUser?.user ?? loggedInUser?.data?.user ?? loggedInUser?.data ?? loggedInUser;
  const isCashAndCarryBigCustomer = Number(customer?.cash_and_carry) === 1
    && String(customer?.cash_and_carry_type ?? "").toLowerCase() === "big";
  const isGoldUser = !isCashAndCarryBigUser(loggedInUser) && isActiveGoldUser(loggedInUser);
  const [cartItems, setCartItems] = useState([]);

  // ✅ always store selected ids as STRING to avoid mismatch
  const [selectedCartIds, setSelectedCartIds] = useState([]);
  const [selectedSavedIds, setSelectedSavedIds] = useState([]);

  const [cartSubTotal, setCartSubTotal] = useState(0);
  const [noCreditItemTotalAmount, setNoCreditItemTotalAmount] = useState(0);
  const [cartCount, setCartCount] = useState(0);

  const [isOfferModalOpen, setOfferModalOpen] = useState(false);
  const [overDueAmount, setOverDueAmount] = useState(0);

  const [subTotal, setSubTotal] = useState(0);
  const [totalPayable, setTotalPayable] = useState(0);
  const [payableBreakdown, setPayableBreakdown] = useState({});

  const [cartLoading, setCartLoading] = useState(false);
  const [updatingQty, setUpdatingQty] = useState({}); // { [id]: true/false }

  const [saveForLaterItems, setSaveForLaterItems] = useState([]);
  const [saveForLaterCount, setSaveForLaterCount] = useState(0);
  const [saveForLaterCategory, setSaveForLaterCategory] = useState([]);
  const [selectedCategory, setSelectedCategory] = useState("All");

  const [appliedOffers, setAppliedOffers] = useState([]);
  const [hasValidOffers, setHasValidOffers] = useState(false);

  const [downloading, setDownloading] = useState(false);
  const [movingLoading, setMovingLoading] = useState(false);
  const [noCreditLoading, setNoCreditLoading] = useState(false);
  const [saveNoCreditLoading, setSaveNoCreditLoading] = useState(false);
  const [saveCheckedLoading, setSaveCheckedLoading] = useState(false);

  // ------ M Coin
  // ✅ only from cart API
  const [mCoinRedeemPoint, setMCoinRedeemPoint] = useState(null);
  const [availableMCoinBalance, setAvailableMCoinBalance] = useState(0);
  const [earnMCoinBalance, setEarnMCoin] = useState(0);
  const [appliedCoins, setAppliedCoins] = useState("");
  const [savedAppliedCoins, setSavedAppliedCoins] = useState(0);
  const [mCoinLoading, setMCoinLoading] = useState(false);
  const maxMCoinAmount = Math.floor(Number(availableMCoinBalance || 0) / 250);
  const prefilledMCoinAmount = Math.floor(Number(earnMCoinBalance || 0) / 250);
  const savedAppliedCoinValue = Math.floor(Number(savedAppliedCoins || 0) / 250);
  const appliedCoinValue = Number(
    appliedCoins === ""
      ? prefilledMCoinAmount
      : appliedCoins || 0
  );
  const appliedCoinCount = appliedCoinValue * 250;
  const [payWithMCoin, setPayWithMCoin] = useState(false);
  
  
  const loadAppliedMCoin = async () => {
    try {
      const res = await getMCoin();
      if (!res?.ok) {
        setSavedAppliedCoins(0);
        return;
      }

      const json = await res.json();
      // console.log("getMCoin json:", json);

      const applied = Number(
        json?.data?.coins ??
        json?.data?.applied_m_coins ??
        json?.applied_m_coins ??
        0
      );

      setSavedAppliedCoins(applied > 0 ? applied : 0);
    } catch (e) {
      // console.error("getMCoin error:", e);
      setSavedAppliedCoins(0);
    }
  };

  useEffect(() => {
    setPayWithMCoin(Number(savedAppliedCoins) > 0);
  }, [savedAppliedCoins]);

  const handlePayWithMCoinToggle = async (e) => {
    const checked = e.target.checked;
    setPayWithMCoin(checked);
    if (!checked && Number(savedAppliedCoins) > 0) {
      await handleRemoveAppliedCoins();
    }
  };

  const getAvailableMCoinBalance = async () => {
    try {
      const res = await getAvailableMCoin();
      if (!res?.ok) {
        setAvailableMCoinBalance(0);
        return;
      }

      const json = await res.json();
      console.log("getAvailableMCoinBalance json:", json);

      const applied = Number(
        json?.data?.coins ??
        json?.data?.availableMCoinBalance ??
        json?.availableMCoinBalance ??
        0
      );

      setAvailableMCoinBalance(applied > 0 ? applied : 0);
    } catch (e) {
      console.error("getAvailableMCoinBalance error:", e);
      setAvailableMCoinBalance(0);
    }
  };
  
  useEffect(() => {
    loadAppliedMCoin();
  }, []);
  
  const finalTotalPayable = Math.max(
    0,
    Number(totalPayable || 0) - Number(savedAppliedCoinValue || 0)
  );

  useEffect(() => {
    const storedCoins = localStorage.getItem("appliedCoins");
    if (storedCoins) {
      setSavedAppliedCoins(Number(storedCoins));
    }
  }, []);

  const handleCoinChange = async(e) => {
    let value = e.target.value;
    if (value === "") {
      setAppliedCoins("");
      return;
    }
    value = Number(value);
    if (isNaN(value) || value < 0) value = 0;
    if (value > maxMCoinAmount) {
      value = maxMCoinAmount;
    }
    setAppliedCoins(value);
    // await getAvailableMCoinBalance();
  };

  const handleApplyCoins = async () => {
    if (mCoinLoading) return;
    const amount = Number(appliedCoins === "" ? prefilledMCoinAmount : appliedCoins || 0);
    if (!amount || amount <= 0) {
      showToast("error", "Please enter a valid amount");
      return;
    }
    if (amount > maxMCoinAmount) {
      showToast("error", "Cannot exceed the maximum M-Coin amount");
      return;
    }
    if (amount > Number(totalPayable || 0)) {
      showToast("error", "Cannot exceed total payable");
      return;
    }
    const coinCount = amount * 250;
    try {
      setMCoinLoading(true);
      const res = await applyMCoin({ applied_m_coins: coinCount });
      const json = await res.json();
      if (json?.res === false) {
        showToast("error", json?.msg || "Failed to apply");
        return;
      } else {
        showToast("success", json?.msg || "Successfully applied M Coin.");
        setSavedAppliedCoins(coinCount);
        setAppliedCoins("");
        await getAvailableMCoinBalance();
        setPayWithMCoin(true);
      }
      
    } catch (e) {
      console.error(e);
      showToast("error", "Apply failed");
    } finally {
      setMCoinLoading(false);
    }
  };
  
  const handleRemoveAppliedCoins = async () => {
    try {
      setMCoinLoading(true);
      const res = await removeMCoin();
      if (!res?.ok) {
        let msg = "Failed to remove applied M Coin";
        try {
          const errJson = await res.json();
          msg = errJson?.msg || errJson?.message || msg;
        } catch {}
        throw new Error(msg);
      }

      const json = await res.json().catch(() => ({}));

      if (json?.res === false) {
        showToast("error", json?.msg || "Failed to remove applied M Coin");
        return;
      }
      showToast("success", json?.msg || "Applied M Coin removed");
      setSavedAppliedCoins(0);
      setAppliedCoins("");
      await loadAppliedMCoin();
      await getAvailableMCoinBalance();
      await cartData();
    } catch (e) {
      console.error("removeMCoin error:", e);
      showToast("error", e?.message || "Failed to remove applied M Coin");
    } finally {
      setMCoinLoading(false);
    }
  };
  // ----------------------------------------------


  // Edit Price -----
    const staffId = useMemo(() => getStoredStaffId(), []);
    const staffUserTitle = useMemo(() => getStoredStaffUserTitle(), []);
    const PRICE_EDIT_STAFF = useMemo(() => new Set(["180", "169", "25606"]), []);
    const normalizedStaffUserTitle = String(staffUserTitle || "")
      .trim()
      .toLowerCase()
      .replace(/_/g, " ");
    const canUpdateSuperPrice = normalizedStaffUserTitle === "manager";
    const isHeadManager = normalizedStaffUserTitle === "head manager";
    const canEditPrice = canUpdateSuperPrice || PRICE_EDIT_STAFF.has(String(staffId || ""));
    const [editPriceById, setEditPriceById] = useState({});      // { [itemId]: "123" }
    const [priceUpdatingById, setPriceUpdatingById] = useState({}); // { [itemId]: true/false }
    const [superPriceUnlockedById, setSuperPriceUnlockedById] = useState({});
    const [superPriceMessagesById, setSuperPriceMessagesById] = useState({});
    const superPriceMessageTimersRef = useRef({});

    const showSuperPriceMessage = (itemId, type, message) => {
      if (superPriceMessageTimersRef.current[itemId]) {
        clearTimeout(superPriceMessageTimersRef.current[itemId]);
      }

      setSuperPriceMessagesById((prev) => ({
        ...prev,
        [itemId]: { type, message },
      }));

      superPriceMessageTimersRef.current[itemId] = setTimeout(() => {
        setSuperPriceMessagesById((prev) => {
          const next = { ...prev };
          delete next[itemId];
          return next;
        });
        delete superPriceMessageTimersRef.current[itemId];
      }, 5000);
    };

    useEffect(() => {
      return () => {
        Object.values(superPriceMessageTimersRef.current).forEach((timer) =>
          clearTimeout(timer)
        );
      };
    }, []);

    useEffect(() => {
      const map = {};
      cartItems.forEach((it) => (map[it.id] = String(it.price ?? "")));
      setEditPriceById(map);
    }, [cartItems]);
  
    // Create handler for Update button
    const handleUpdatePrice = async (itemId) => {
      const priceStr = editPriceById[itemId];
      const priceNum = Number(priceStr);
      if (!Number.isFinite(priceNum) || priceNum <= 0) {
        if (canUpdateSuperPrice) {
          showSuperPriceMessage(itemId, "error", "Enter valid price");
        } else {
          showToast("error", "Enter valid price");
        }
        return;
      }
      try {
        setPriceUpdatingById((p) => ({ ...p, [itemId]: true }));
        const updatePrice = canUpdateSuperPrice
          ? updateCartItemPriceWithSuperPrice
          : updateCartItemPrice;
        const data = await updatePrice({ id: itemId, price: priceNum });
        const updatedPrice = Number(data?.price ?? priceNum);
        const updatedQuantity = data?.quantity != null ? Number(data.quantity) : null;
        const normalPrice = data?.normal_price != null ? Number(data.normal_price) : null;
        const superPrice = data?.super_price != null ? Number(data.super_price) : null;
        // ✅ update UI locally (or call your fetchCart())
        setCartItems((prev) =>
          prev.map((x) =>
            x.id === itemId
              ? {
                  ...x,
                  price: updatedPrice,
                  ...(normalPrice ? { normal_price: normalPrice } : {}),
                  ...(superPrice ? { super_price: superPrice } : {}),
                  ...(updatedQuantity ? { quantity: updatedQuantity } : {}),
                }
              : x
          )
        );
        setEditPriceById((p) => ({ ...p, [itemId]: String(updatedPrice) }));
        if (canUpdateSuperPrice) {
          showSuperPriceMessage(itemId, "success", data?.msg || "Price had updated.");
        } else {
          showToast("success", data?.msg || "Price had updated.");
        }
        window.dispatchEvent(new Event("cart-updated"));
      } catch (err) {
        console.error(err);
        const message = err?.data?.msg || err?.message || "Price update failed";
        if (canUpdateSuperPrice) {
          if (String(message).toLowerCase().includes("less than super price")) {
            const refreshedItems = await cartData();
            const cartItem = refreshedItems.find(
              (item) => String(item.id) === String(itemId)
            );

            if (cartItem?.price != null) {
              setEditPriceById((prev) => ({
                ...prev,
                [itemId]: String(cartItem.price),
              }));
            }
          }
          showSuperPriceMessage(itemId, "error", message);
        } else {
          showToast("error", message);
        }
      } finally {
        setPriceUpdatingById((p) => ({ ...p, [itemId]: false }));
      }
    };
    // Edit Price End ---------

  // ✅ updateProductQty alerts
  const [qtyAlertsById, setQtyAlertsById] = useState({});

  const navigate = useNavigate();

  /** ✅ debounce + avoid stale */
  const cartItemsRef = useRef([]);
  const qtyTimersRef = useRef({}); // { [cartId]: timeoutId }

  useEffect(() => {
    cartItemsRef.current = cartItems;
  }, [cartItems]);

  // cleanup timers on unmount
  useEffect(() => {
    return () => {
      Object.values(qtyTimersRef.current || {}).forEach((t) => clearTimeout(t));
      qtyTimersRef.current = {};
    };
  }, []);

  const handleCheckout = () => {
    navigate("/company");
  };

  const getImageUrl = (url) => {
    if (!url) return noImage;
    if (String(url).startsWith("http")) return url;
    const BACKEND = process.env.REACT_APP_BACKEND_URL || "https://mazingbusiness.com";
    return `${BACKEND}/${String(url).replace(/^\/+/, "")}`;
  };

  /** ✅ saved items derived from API */
  const [savedItems, setSavedItems] = useState([]);

  useEffect(() => {
    const initialSavedItems = (saveForLaterItems || []).map((it) => ({
      id: it?.id,
      name: it?.product?.name || it?.product_name || "",
      price: Number(it?.price || it?.product?.unit_price || 0),
      qty: Number(it?.quantity || 0),
      category: it?.product?.category?.name || "UNCATEGORIZED",
      image: it?.product?.images?.[0]?.file_name || "",
      cash_and_carry_item: it?.product?.cash_and_carry_item || "0",
    }));
    setSavedItems(initialSavedItems);
  }, [saveForLaterItems]);

  /** ✅ updateProductQty checker */
  const checkQtyAlert = async (item) => {
    try {
      const productId = item?.product?.id || item?.product_id;
      const qty = Number(item?.quantity || 1);
      if (!productId || qty <= 0) return;

      const data = await updateProductQty(productId, qty);
      const msg = (data?.increasePriceText || "").trim();
      const goldMinimumQty = getGoldMinimumQuantity(item);
      const goldPriceAlert = isGoldUser && goldMinimumQty > 0 && qty < goldMinimumQty
        ? `ALERT : Add at least ${goldMinimumQty} pcs to unlock the Super Price.`
        : "";
      const alertMessage = [msg, goldPriceAlert].filter(Boolean).join("\n");

      setQtyAlertsById((prev) => {
        if (alertMessage) return { ...prev, [item.id]: alertMessage };
        if (!prev[item.id]) return prev;
        const next = { ...prev };
        delete next[item.id];
        return next;
      });
    } catch (e) {
      console.error("checkQtyAlert error:", e);
    }
  };

  const cartData = async () => {
    setCartLoading(true);
    try {
      const responseData = await cart();
      if (responseData?.res) {
        const cart_item = responseData.cart_item || [];

        const otherTotal = Number(responseData.other_item_total_amount || 0);
        const noCreditTotal = Number(responseData.no_credit_item_total_amount || 0);
        const cartSubTotalAmount = Number(responseData.cart_sub_total_amount || 0);
        const overDue = Number(responseData.over_due_amount || 0);
        const payable = Number(responseData.payable_amount || 0);
        const payableDetails = responseData.payable_breakdown || {};

        const offerDetails = responseData.offerDetails ?? [];
        const offerDetailsList = Array.isArray(offerDetails)
          ? offerDetails
          : offerDetails
            ? [offerDetails]
            : [];
        const validOffers = responseData.valid_offers || [];
        setHasValidOffers(
          Array.isArray(validOffers)
            ? validOffers.length > 0
            : Array.isArray(validOffers?.data) && validOffers.data.length > 0
        );
        const appliedOfferIds = [
          ...new Set(
            cart_item
              .map((item) => item?.applied_offer_id)
              .filter((id) => id !== null && id !== undefined && id !== "")
              .map(String)
          ),
        ];
        const appliedOfferList = appliedOfferIds.map((id) => {
          const appliedDetails = offerDetailsList.find(
            (offer) => String(offer?.id) === id
          );
          if (appliedDetails) return appliedDetails;
          const details = validOffers.find((offer) => String(offer?.id) === id);
          if (details) return details;
          return { id, offer_name: `Offer ${id}` };
        });
        const save_for_later = responseData.save_for_later || [];
        const save_for_later_category = responseData.save_for_later_category || [];

        const redeemPointRaw = responseData?.m_coin_redeem_point;
        const redeemPoint =
          redeemPointRaw !== null &&
          redeemPointRaw !== undefined &&
          redeemPointRaw !== ""
            ? Number(redeemPointRaw)
            : null;



        setCartItems(cart_item);
        setCartCount(cart_item.length);

        setCartSubTotal(otherTotal);
        setNoCreditItemTotalAmount(noCreditTotal);
        setOverDueAmount(overDue);

        const availableMCoin = Number(responseData.availableMCoinBalance || 0);
        const earnMCoin = Number(responseData.earnMCoin || 0);
        setAvailableMCoinBalance(availableMCoin);
        setEarnMCoin(earnMCoin);

        // ✅ set only from API
        setMCoinRedeemPoint(
          redeemPoint && !Number.isNaN(redeemPoint) && redeemPoint > 0
            ? redeemPoint
            : null
        );

        setSubTotal(cartSubTotalAmount);
        setTotalPayable(payable);
        setPayableBreakdown(payableDetails);

        setSaveForLaterItems(save_for_later);
        setSaveForLaterCount(save_for_later.length);
        setSaveForLaterCategory(save_for_later_category);

        setAppliedOffers(appliedOfferList);

        // ✅ clean selections that no longer exist (string compare)
        setSelectedCartIds((prev) =>
          prev.filter((id) => cart_item.some((x) => String(x.id) === String(id)))
        );
        setSelectedSavedIds((prev) =>
          prev.filter((id) => save_for_later.some((x) => String(x.id) === String(id)))
        );

        return cart_item;
      }

      setHasValidOffers(false);
      return [];
    } catch (e) {
      console.error(e);
      setHasValidOffers(false);
      return [];
    } finally {
      setCartLoading(false);
    }
  };

  /** ✅ initial load + listen global event */
  useEffect(() => {
    cartData();
    const handler = () => cartData();
    window.addEventListener("cart-updated", handler);
    return () => window.removeEventListener("cart-updated", handler);
  }, []);

  /** ✅ compute totals locally for UI */
  useEffect(() => {
    let other = 0;
    let noCredit = 0;

    for (const item of cartItems) {
      const qty = Number(item?.quantity || 1);
      const lineTotal = Number(item?.price || 0) * qty;

      if (Number(item?.product?.cash_and_carry_item) === 1) noCredit += lineTotal;
      else other += lineTotal;
    }

    setCartSubTotal(other);
    setNoCreditItemTotalAmount(noCredit);

  }, [cartItems]);

  /** ✅ body scroll lock */
  useEffect(() => {
    document.body.style.overflow = isCartVisible ? "hidden" : "auto";
    return () => {
      document.body.style.overflow = "auto";
    };
  }, [isCartVisible]);

  useEffect(() => {
    if (isCartVisible) setSelectedCategory("All");
  }, [isCartVisible]);

  // ✅ per-row button loader
  const [actionLoading, setActionLoading] = useState({ id: null, type: null });

  /** ✅ qty handlers (debounced) + updateProductQty call */
  const handleQtyChange = (itemId, rawValue) => {
    const newQty = Math.max(1, Number(rawValue) || 1);

    // update UI immediately
    setCartItems((prev) =>
      prev.map((i) => (i.id === itemId ? { ...i, quantity: newQty } : i))
    );

    // clear old timer
    if (qtyTimersRef.current[itemId]) {
      clearTimeout(qtyTimersRef.current[itemId]);
      delete qtyTimersRef.current[itemId];
    }

    setUpdatingQty((p) => ({ ...p, [itemId]: true }));

    qtyTimersRef.current[itemId] = setTimeout(async () => {
      try {
        const previousItem = (cartItemsRef.current || []).find((x) => x.id === itemId);
        const previousPrice = Number(previousItem?.price || 0);

        await updateQuantity({ cart_id: itemId, quantity: newQty, staffUserTitle });

        // ✅ updateProductQty message
        const currentItem = (cartItemsRef.current || []).find((x) => x.id === itemId);
        if (currentItem) {
          await checkQtyAlert({ ...currentItem, quantity: newQty });
        }

        const refreshedItems = await cartData();
        const refreshedItem = refreshedItems.find((x) => x.id === itemId);
        const refreshedPrice = Number(refreshedItem?.price || 0);

        if (canUpdateSuperPrice && refreshedPrice > previousPrice + 0.009) {
          showSuperPriceMessage(
            itemId,
            "warning",
            "Price had change because of the quantity is less than the super price quantity"
          );
        }
        window.dispatchEvent(new Event("cart-updated"));
      } catch (err) {
        console.error(err);
        await cartData();
      } finally {
        setUpdatingQty((p) => ({ ...p, [itemId]: false }));
        if (qtyTimersRef.current[itemId]) {
          clearTimeout(qtyTimersRef.current[itemId]);
          delete qtyTimersRef.current[itemId];
        }
      }
    }, 500);
  };

  const handleQtyBlur = async (item) => {
    const itemId = item?.id;
    if (!itemId) return;

    // Blurring an unchanged field must not call either quantity API.
    if (!qtyTimersRef.current[itemId]) return;

    clearTimeout(qtyTimersRef.current[itemId]);
    delete qtyTimersRef.current[itemId];

    setUpdatingQty((p) => ({ ...p, [itemId]: true }));
    try {
      const previousPrice = Number(item?.price || 0);

      await updateQuantity({
        cart_id: itemId,
        quantity: Number(item.quantity || 1),
        staffUserTitle,
      });

      await checkQtyAlert(item);

      const refreshedItems = await cartData();
      const refreshedItem = refreshedItems.find((x) => x.id === itemId);
      const refreshedPrice = Number(refreshedItem?.price || 0);

      if (canUpdateSuperPrice && refreshedPrice > previousPrice + 0.009) {
        showSuperPriceMessage(
          itemId,
          "warning",
          "Price had change because of the quantity is less than the super price quantity"
        );
      }
    } catch (err) {
      console.error(err);
      await cartData();
    } finally {
      setUpdatingQty((p) => ({ ...p, [itemId]: false }));
    }
  };

  /** ✅ Save/Move single */
  const moveToSaveForLater = async (cart_id) => {
    if (!cart_id) return console.error("Invalid cart_id:", cart_id);
    try {
      setActionLoading({ id: cart_id, type: "save" });
      await saveForLater({ cart_id: Number(cart_id) });
      await cartData();
    } catch (e) {
      console.error(e);
    } finally {
      setActionLoading({ id: null, type: null });
    }
  };

  const moveItemToCart = async (cart_id) => {
    if (!cart_id) return console.error("Invalid cart_id:", cart_id);
    try {
      setActionLoading({ id: cart_id, type: "move" });
      await moveToCart({ cart_id: Number(cart_id) });
      await cartData();
    } catch (e) {
      console.error(e);
    } finally {
      setActionLoading({ id: null, type: null });
    }
  };

  /** ✅ selection */
  const handleCartCheckbox = (id) => {
    const cid = String(id);
    setSelectedCartIds((prev) =>
      prev.includes(cid) ? prev.filter((x) => x !== cid) : [...prev, cid]
    );
  };

  const handleSavedCheckbox = (id) => {
    const sid = String(id);
    setSelectedSavedIds((prev) =>
      prev.includes(sid) ? prev.filter((x) => x !== sid) : [...prev, sid]
    );
  };

  const toggleSelectAllCart = () => {
    if (!cartItems.length) return;
    const allIds = cartItems.map((x) => String(x.id));
    const allSelected = allIds.every((id) => selectedCartIds.includes(id));
    setSelectedCartIds(allSelected ? [] : allIds);
  };

  const toggleSelectAllSaved = () => {
    const currentIds = filteredSavedItems.map((item) => String(item.id));
    setSelectedSavedIds((prev) => {
      const allSelected = currentIds.every((id) => prev.includes(id));
      return allSelected
        ? prev.filter((id) => !currentIds.includes(id))
        : [...new Set([...prev, ...currentIds])];
    });
  };

  /** ✅ bulk actions */
  const moveToSaveAllNoCreditItems = async () => {
    setSaveNoCreditLoading(true);
    try {
      await saveAllNoCreditItems();
      await cartData();
    } catch (e) {
      console.error(e);
      alert(e?.message || "Failed to save no-credit items.");
    } finally {
      setSaveNoCreditLoading(false);
    }
  };

  const moveAllNoCreditItemsToCart = async () => {
    setNoCreditLoading(true);
    try {
      await moveAllNoCreditItems();
      await cartData();
    } catch (e) {
      console.error(e);
      alert(e?.message || "Failed to move no-credit items.");
    } finally {
      setNoCreditLoading(false);
    }
  };

  const deleteFromCart = async (id, qty) => {
    await updateQuantity({ cart_id: id, quantity: Number(qty), staffUserTitle });
    await cartData();
  };

  const deleteFromSaved = async (id) => {
    await deleteFromSaveForLaterItem({ id });
    await cartData();
  };

  /** ✅ statement download */
  const forceDownload = (fileUrl, fileName = "statement.pdf") => {
    const a = document.createElement("a");
    a.href = fileUrl;
    a.setAttribute("download", fileName);
    a.setAttribute("target", "_blank");
    document.body.appendChild(a);
    a.click();
    a.remove();
  };

  const downloadStatement = async () => {
    setDownloading(true);
    try {
      const data = await statementDownload();
      if (!data?.pdf_url) throw new Error("pdf_url not found");
      const fileName = data.pdf_url.split("/").pop() || "statement.pdf";
      forceDownload(data.pdf_url, fileName);
    } catch (e) {
      console.error(e);
      alert(e.message || "Download failed");
    } finally {
      setDownloading(false);
    }
  };

  const handleMoveCheckedToCart = async () => {
    const idsCsv = filteredSavedItems
      .filter((it) => selectedSavedIds.includes(String(it.id)))
      .map((it) => String(it.id))
      .join(",");

    if (!idsCsv) return;

    setMovingLoading(true);
    try {
      await moveToCartAllSelectedItems({ idsCsv });
      await cartData();
      setSelectedSavedIds([]);
    } catch (e) {
      console.error(e);
      alert(e?.message || "Failed to move items.");
    } finally {
      setMovingLoading(false);
    }
  };

  const handleSaveForLaterAllCheckedToCart = async () => {
    // ✅ FIX: use selectedCartIds (not saved)
    const idsCsv = (cartItems || [])
      .filter((it) => selectedCartIds.includes(String(it.id)))
      .map((it) => String(it.id))
      .join(",");

    if (!idsCsv) return;

    setSaveCheckedLoading(true);
    try {
      await saveForLaterAllSelectedItems({ idsCsv });
      await cartData();
      setSelectedCartIds([]);
    } catch (e) {
      console.error(e);
      alert(e?.message || "Failed to save items for later.");
    } finally {
      setSaveCheckedLoading(false);
    }
  };

  const categoryCounts = (savedItems || []).reduce((acc, item) => {
    const category = item.category || "UNCATEGORIZED";
    acc[category] = (acc[category] || 0) + 1;
    return acc;
  }, {});

  

  const removeAppliedOffer = async (offerId) => {
    try {
      const res = await removeOffer(offerId);
      const json = await res.json();
      if (json?.res === false) {
        showToast("error", json?.msg || "Offer remove failed");
        await cartData();
        return;
      }
      showToast("success", json?.msg || "Offer removed.");
    } catch (e) {
      console.error(e);
      showToast("error", e?.message || "Something went wrong");
    } finally {
      await cartData();
    }
  };

  const filteredSavedItems =
    selectedCategory === "All"
      ? savedItems
      : savedItems.filter(
          (item) => (item.category || "UNCATEGORIZED") === selectedCategory
        );

  // Show Message
  const showToast = (icon, title) => {
    Swal.fire({
      target: document.body,
      toast: true,
      position: "top-end",
      icon,
      title,
      showConfirmButton: false,
      timer: 2500,
      timerProgressBar: true,
      customClass: {
        container: "swal-toast-container",
        popup: "swal-toast-popup",
      },
    });
  };

  return (
    <>
      <div
        className={`cart-overlay ${isCartVisible ? "cart-overlay-show" : ""}`}
        onClick={toggleCart}
      ></div>

      <div className={`cart-panel ${isCartVisible ? "slide-in" : "slide-out"}`}>
        <div className="cart-wrapper">
          <div className="cart-left">
            <div className="backSec">
              <button type="button" onClick={toggleCart}>
                <MdArrowBackIos /> BACK TO STORE
              </button>
            </div>

            {/* Shopping Cart */}
            {cartItems.length > 0 && (
              <div className="cart-section">
                <h2>
                  <span>
                    Shopping Cart <BiSolidCart />
                  </span>
                  <span className="Cartitem">{cartItems.length} Items</span>
                </h2>

                <div className="cart-table-container">
                  <table className="order-table">
                    <thead>
                      <tr>
                        <th>
                          <label className="animated-checkbox">
                            <input
                              type="checkbox"
                              onChange={toggleSelectAllCart}
                              checked={
                                cartItems.length > 0 &&
                                selectedCartIds.length === cartItems.length
                              }
                            />
                            <span className="custom-check"></span>
                          </label>
                        </th>
                        <th className="narrow1">Product</th>
                        <th>Price</th>
                        <th className="narrow3">Quantity</th>
                        <th>Total</th>
                        <th>Action</th>
                      </tr>
                    </thead>

                    <tbody>
                      {cartItems.map((item) => (
                        <tr
                          key={item.id}
                          className={item?.applied_offer_id != null ? "tem-row" : ""}
                        >
                          <td data-label="">
                            {item?.product?.is_reward_product == 0 && (
                              <label className="animated-checkbox">
                                <input
                                  type="checkbox"
                                  checked={selectedCartIds.includes(String(item.id))}
                                  onChange={() => handleCartCheckbox(item.id)}
                                />
                                <span className="custom-check"></span>
                              </label>
                            )}
                          </td>

                          <td className="narrow1" data-label="Product">
                            <div className="cartproduct">
                              <img
                                src={getProductImage(item?.product)}
                                alt={item?.product?.name || "Product"}
                                width="70"
                                onError={(e) => {
                                  e.currentTarget.src = noImage;
                                }}
                              />

                              <div className="cartproduct-details">
                                <span className="product-name">{item?.product?.name}</span>
                                {!isCashAndCarryBigCustomer && item?.product?.is_reward_product == 0 && (
                                  <span className="m-coin">
                                    Earn M Coin :{" "}
                                    <strong>
                                      {(() => {
                                        const lineAmount =
                                          Number(item.price || 0) * Number(item.quantity || 1);

                                        const itemMCoin =
                                          Number(item?.product?.current_stock) === 1
                                            ? Number(item?.product?.c_instock_m_coin || 0) * lineAmount
                                            : Number(item?.product?.c_m_coin || 0) * lineAmount;

                                        return twoDecimal(itemMCoin);
                                      })()}
                                    </strong>
                                  </span>
                                )}
                                {item?.product?.cash_and_carry_item == 1 && (
                                  <span className="no-credit">No Credit Item</span>
                                )}

                                {item?.applied_offer_id != null && (
                                  <span className="applied-offer-tag">
                                    {appliedOffers.find(
                                      (offer) =>
                                        String(offer?.id) ===
                                        String(item.applied_offer_id)
                                    )?.offer_name || "Offer"}{" "}
                                    Applied
                                  </span>
                                )}
                                </div>

                                {false &&
                                  canUpdateSuperPrice &&
                                  getSuperPrice(item) > 0 &&
                                  String(item?.product?.special_price_message || "").trim() && (
                                  <div className="cart-super-price-note">
                                    {item?.product?.special_price_message || ""}
                                  </div>
                                )}
                                </div>

                                {false &&
                                  canUpdateSuperPrice &&
                                  getSuperPrice(item) > 0 &&
                                  String(item?.product?.special_price_message || "").trim() && (
                                  <div className="cart-super-price-note">
                                    {item?.product?.special_price_message || ""}
                                  </div>
                                )}
                            <div className="ratingGrp">
                              <div className="ratingGrpLft">
                                {renderWarrantyTag(item?.product)}
                              </div>
                              {fastDeliveryTag(item?.product)}
                            </div>

                            {/* ✅ updateProductQty ALERT */}
                            {item?.product?.is_reward_product == 0 && qtyAlertsById[item.id] && (
                              <div className="cart-qty-alert" style={{ whiteSpace: "pre-line" }}>
                                {qtyAlertsById[item.id]}
                              </div>
                            )}
                          </td>

                          <td
                            className={`cartprice ${
                              (canEditPrice || isHeadManager) && !isGoldUser
                                ? "cart-price-editor-cell"
                                : ""
                            }`}
                            data-label="Price"
                          >
                            {canEditPrice && !isGoldUser ? (
                              <div>
                                <div className="cart-price-edit-row">
                                {(!canUpdateSuperPrice || superPriceUnlockedById[item.id]) && (
                                  <>
                                <span>₹</span>

                                <input
                                  type="number"
                                  min="0"
                                  step="0.01"
                                  value={editPriceById[item.id] ?? ""}
                                  onChange={(e) =>
                                    setEditPriceById((p) => ({ ...p, [item.id]: e.target.value }))
                                  }
                                  className="cart-price-edit-input"
                                />
                                  </>
                                )}

                                {canUpdateSuperPrice && !superPriceUnlockedById[item.id] && (
                                  <span className="cart-price-readonly">
                                    ₹ {twoDecimal(item.price)}
                                  </span>
                                )}

                                {canUpdateSuperPrice && !superPriceUnlockedById[item.id] ? (
                                  <button type="button" onClick={() =>
                                    setSuperPriceUnlockedById((p) => ({
                                      ...p,
                                      [item.id]: true,
                                    }))
                                  }
                                    className="cart-unlock-super-price-btn"
                                  >
                                    Unlock Super Price
                                  </button>
                                ) : (
                                  <button
                                    type="button"
                                    onClick={() => handleUpdatePrice(item.id)}
                                    disabled={!!priceUpdatingById[item.id]}
                                    className={`cart-price-update-btn ${
                                      priceUpdatingById[item.id] ? "is-loading" : ""
                                    }`}
                                  >
                                    {priceUpdatingById[item.id] ? "Updating..." : "Update"}
                                  </button>
                                )}
                                </div>

                                {((canUpdateSuperPrice && superPriceUnlockedById[item.id]) ||
                                  isHeadManager) &&
                                  getSuperPrice(item) > 0 &&
                                  String(item?.product?.special_price_message || "").trim() && (
                                  <div className="cart-super-price-note">
                                    {item?.product?.special_price_message || ""}
                                  </div>
                                )}
                                {superPriceMessagesById[item.id] && (
                                  <div
                                    className={`cart-super-price-feedback is-${
                                      superPriceMessagesById[item.id].type
                                    }`}
                                  >
                                    {superPriceMessagesById[item.id].message}
                                  </div>
                                )}
                              </div>
                            ) : (
                              <div>
                                <span>₹ {twoDecimal(item.price)}</span>
                                {isHeadManager &&
                                  getSuperPrice(item) > 0 &&
                                  String(item?.product?.special_price_message || "").trim() && (
                                  <div className="cart-super-price-note">
                                    {item?.product?.special_price_message || ""}
                                  </div>
                                )}
                              </div>
                            )}
                          </td>

                          <td className="narrow3 cart-quantity-cell" data-label="Quantity">
                            <input
                              type="number"
                              min={isGoldUser ? getGoldMinimumQuantity(item) || 1 : 1}
                              step={isGoldUser ? getGoldMinimumQuantity(item) || 1 : 1}
                              value={item.quantity}
                              // disabled={shouldDisableQuantityForSuperPrice(item, canUpdateSuperPrice)}
                              // title={
                              //   shouldDisableQuantityForSuperPrice(item, canUpdateSuperPrice)
                              //     ? "Quantity is locked while price is below user's discount price."
                              //     : undefined
                              // }
                              onChange={(e) => handleQtyChange(item.id, e.target.value)}
                              onBlur={() => handleQtyBlur(item)}
                            />
                            {updatingQty[item.id] && (
                              <span className="qty-loader">Updating...</span>
                            )}
                          </td>

                          <td className="cartprice cart-total-cell" data-label="Total">
                            ₹ {twoDecimal(Number(item.quantity || 1) * Number(item.price || 0))}
                          </td>

                          <td data-label="Action">
                            {item?.product?.is_reward_product == 0 && (
                              <button
                                onClick={() => moveToSaveForLater(item.id)}
                                disabled={
                                  actionLoading.id === item.id &&
                                  actionLoading.type === "save"
                                }
                              >
                                {actionLoading.id === item.id &&
                                actionLoading.type === "save" ? (
                                  <span className="btn-loader">Saving...</span>
                                ) : (
                                  <img src={SaveLatericon} alt="SaveLatericon" />
                                )}
                              </button>
                            )}

                            <button onClick={() => deleteFromCart(item.id, 0)}>
                              <img src={Deleteicon} alt="Deleteicon" />
                            </button>
                          </td>
                        </tr>
                      ))}
                    </tbody>
                  </table>
                </div>

                <div className="cartSubtotal">
                  <label>
                    Subtotal: <span>₹{twoDecimal(subTotal)}</span>
                  </label>

                  <div className="section-buttons">
                    <button
                      className="greenbtn"
                      onClick={handleSaveForLaterAllCheckedToCart}
                      disabled={!selectedCartIds.length}
                    >
                      {saveCheckedLoading ? "Saving..." : "Save all checked item for later"}
                    </button>

                    <button className="bluebtn" onClick={moveToSaveAllNoCreditItems}>
                      {saveNoCreditLoading ? "Saving..." : "Save all no credit item for later"}
                    </button>
                  </div>
                </div>
              </div>
            )}

            {/* Saved For Later */}
            {savedItems.length > 0 && (
              <div className="cart-section">
                <h2>
                  <span>Saved For Later</span>
                  <span className="Cartitem">{savedItems.length} Items</span>
                </h2>

                {/* Category Tabs */}
                <div className="cart-Category-Tabs">
                  <h3>Selected Categories</h3>

                  {Object.keys(categoryCounts).length > 0 && (
                    <div className="category-tabs">
                      <span
                        className={`tab ${selectedCategory === "All" ? "active" : ""}`}
                        onClick={() => setSelectedCategory("All")}
                      >
                        All ({savedItems.length})
                      </span>

                      {Object.entries(categoryCounts).map(([cat, count]) => (
                        <span
                          key={cat}
                          className={`tab ${selectedCategory === cat ? "active" : ""}`}
                          onClick={() => setSelectedCategory(cat)}
                        >
                          {cat} ({count})
                        </span>
                      ))}
                    </div>
                  )}
                </div>

                {/* Filtered Table */}
                {filteredSavedItems.length > 0 && (
                  <div className="cart-table-container">
                    <table className="order-table">
                      <thead>
                        <tr>
                          <th>
                            <label className="animated-checkbox">
                              <input
                                type="checkbox"
                                onChange={toggleSelectAllSaved}
                                checked={
                                  filteredSavedItems.length > 0 &&
                                  filteredSavedItems.every((x) =>
                                    selectedSavedIds.includes(String(x.id))
                                  )
                                }
                              />
                              <span className="custom-check"></span>
                            </label>
                          </th>
                          <th>Product</th>
                          <th>Price</th>
                          <th className="narrow5">Added Quantity</th>
                          <th>Total</th>
                          <th>Action</th>
                        </tr>
                      </thead>

                      <tbody>
                        {filteredSavedItems.map((item) => (
                          <tr key={item.id}>
                            <td data-label="">
                              <label className="animated-checkbox">
                                <input
                                  type="checkbox"
                                  checked={selectedSavedIds.includes(String(item.id))}
                                  onChange={() => handleSavedCheckbox(item.id)}
                                />
                                <span className="custom-check"></span>
                              </label>
                            </td>

                            <td className="narrow1" data-label="Product">
                              <div className="cartproduct">
                                <img
                                  src={getImageUrl(item.image)}
                                  alt={item?.name || "Product"}
                                  width="70"
                                  onError={(e) => {
                                    e.currentTarget.onerror = null;
                                    e.currentTarget.src = noImage;
                                  }}
                                />
                                {item.name}
                                {item.cash_and_carry_item == 1 && (
                                  <span className="no-credit">No Credit Item</span>
                                )}
                              </div>
                            </td>

                            <td className="cartprice" data-label="Price">
                              ₹ {twoDecimal(item.price)}
                            </td>

                            <td className="narrow5" data-label="Added Quantity">
                              <span>{item.qty || 1}</span>
                            </td>

                            <td className="cartprice" data-label="Total">
                              ₹ {(Number(item.price || 0) * Number(item.qty || 1)).toFixed(2)}
                            </td>

                            <td data-label="Action">
                              <button
                                onClick={() => moveItemToCart(item.id)}
                                disabled={
                                  actionLoading.id === item.id &&
                                  actionLoading.type === "move"
                                }
                              >
                                {actionLoading.id === item.id &&
                                actionLoading.type === "move" ? (
                                  <span className="btn-loader">Moving...</span>
                                ) : (
                                  <img src={SaveLatericon1} alt="SaveLatericon1" />
                                )}
                              </button>

                              <button onClick={() => deleteFromSaved(item.id)}>
                                <img src={Deleteicon} alt="Deleteicon" />
                              </button>
                            </td>
                          </tr>
                        ))}
                      </tbody>
                    </table>
                  </div>
                )}

                <div className="cartSubtotal">
                  <div className="section-buttons">
                    <button
                      className="greenbtn"
                      onClick={handleMoveCheckedToCart}
                      disabled={!selectedSavedIds.length}
                    >
                      {movingLoading ? "Moving..." : "Move all checked item for cart"}
                    </button>

                    <button className="bluebtn" onClick={moveAllNoCreditItemsToCart}>
                      {noCreditLoading ? "Moving..." : "Move all no credit item for cart"}
                    </button>
                  </div>
                </div>
              </div>
            )}
          </div>
          {/* Right Summary */}
          <div className="cart-summary">
            <div className="cart-panel-header">
              <button className="cart-close-btn" onClick={toggleCart}>
                <FiX />
              </button>
            </div>

            <div className="cart-summary-content">
              <h3>Summary</h3>

              <label>
                No Credit Item Subtotal:<span>₹ {twoDecimal(noCreditItemTotalAmount)}</span>
              </label>

              <label>
                Other Item Subtotal:<span>₹{twoDecimal(cartSubTotal)}</span>
              </label>

              {overDueAmount > 0 && (
                <label>
                  Overdue Amount:<span>₹ {twoDecimal(overDueAmount)}</span>
                </label>
              )}

              {!isCashAndCarryBigCustomer && <div className="mcoin-balance">
                <div>
                  <span className="label">You Can Earn M Coins with this order</span>
                  <strong>{twoDecimal(earnMCoinBalance)}</strong>
                </div>
                <div className="value">
                  ₹{twoDecimal(Math.floor(earnMCoinBalance / 250))}
                </div>
              </div>}

              {availableMCoinBalance > 0 && (
                <>
                  <div className="pay-mcoin-toggle">
                    <label className="pay-mcoin-checkbox cart-pay-mcoin-checkbox">
                      <input
                        type="checkbox"
                        checked={payWithMCoin}
                        onChange={handlePayWithMCoinToggle}
                        disabled={mCoinLoading}
                      />
                      <span>Pay With M Coin</span>
                    </label>
                  </div>

                  {payWithMCoin && (
                    <div className="mcoin-card">
                      <div className="mcoin-header">
                        <h4>M Coin Wallet</h4>
                        <p>Use your coins and save more on this order</p>
                      </div>

                      <div className="mcoin-balance">
                        <div>
                          <span className="label">Available Coin Value</span>
                          <strong>₹{twoDecimal(Math.floor(availableMCoinBalance / 250))}</strong>
                        </div>
                        <div className="value">
                          {twoDecimal(availableMCoinBalance)} M Coins
                        </div>
                      </div>

                      {savedAppliedCoins > 0 && (
                        <div className="mcoin-applied">
                          <div className="mcoin-applied-left">
                            <span className="label">Applied Coins</span>
                            <strong className="coins">{twoDecimal(savedAppliedCoins)} Coins</strong>
                            <div className="value">₹{twoDecimal(savedAppliedCoinValue)}</div>
                          </div>

                          <button
                            type="button"
                            className="mcoin-delete-btn"
                            onClick={handleRemoveAppliedCoins}
                            disabled={mCoinLoading}
                          >
                            {mCoinLoading ? (
                              <span className="mcoin-delete-loader"></span>
                            ) : (
                              <FiTrash2 />
                            )}
                          </button>
                        </div>
                      )}

                      {savedAppliedCoins <= 0 && (
                      <div className="mcoin-apply">
                          <label htmlFor="mcoinInput" className="mcoin-label">
                            Apply M-Coin Amount
                            <span>{twoDecimal(appliedCoinCount)} M Coins</span>
                          </label>

                          <div className="mcoin-input-row">
                            <input
                              id="mcoinInput"
                              type="text"
                              className="mcoin-input"
                              placeholder="Enter amount"
                              value={appliedCoins === "" ? twoDecimal(prefilledMCoinAmount) : appliedCoins}
                              onChange={handleCoinChange}
                              onKeyDown={(e) => {
                                if (e.key === "Enter") {
                                  e.preventDefault();
                                  handleApplyCoins();
                                }
                              }}
                              max={maxMCoinAmount}
                            />

                            <button
                              type="button"
                              onClick={handleApplyCoins}
                              disabled={mCoinLoading}
                            >
                              {mCoinLoading ? "Applying..." : "Apply"}
                            </button>
                          </div>

                          <small>Max: ₹{twoDecimal(maxMCoinAmount)}</small>
                      </div>
                      )}
                    </div>
                  )}
                </>
              )}

              <button className="download-pdf" onClick={downloadStatement}>
                <BsCloudArrowDownFill />{" "}
                {downloading ? "Downloading..." : "Download Statement"}
              </button>
            </div>

            {/* Cart Footer */}
            <div className="cart-panel-footer">
              <div className="subtotal">
                <div className="subtotal-main">
                  {savedAppliedCoinValue > 0 && (
                    <div className="cart-mcoin-discount">
                      M Coin Discount Applied: - ₹ {twoDecimal(savedAppliedCoinValue)}
                    </div>
                  )}
                </div>
              </div>
              <div className="subtotal">
                <div className="subtotal-main">
                  Total Payable: <span>₹ {twoDecimal(finalTotalPayable)}</span>
                  <span className="payable-info-tooltip" tabIndex="0" aria-label="View total payable breakdown">
                    <FiInfo aria-hidden="true" />
                    <span className="payable-info-tooltip-content" role="tooltip">
                      <span><b>Cash & Carry items</b><em>₹ {twoDecimal(payableBreakdown.cash_and_carry_amount)}</em></span>
                      <span><b>Other item subtotal</b><em>₹ {twoDecimal(payableBreakdown.other_item_subtotal_amount)}</em></span>
                      <span><b>Overdue amount</b><em>₹ {twoDecimal(payableBreakdown.overdue_amount)}</em></span>
                      <span><b>Credit-limit excess</b><em>₹ {twoDecimal(payableBreakdown.credit_limit_excess_amount)}</em></span>
                      {savedAppliedCoinValue > 0 && (
                        <span><b>M-Coin discount</b><em>- ₹ {twoDecimal(savedAppliedCoinValue)}</em></span>
                      )}
                    </span>
                  </span>
                </div>
              </div>
              {appliedOffers.map((offer) => (
                <button
                  key={offer.id}
                  className="checkout-btn Remove-btn"
                  onClick={() => removeAppliedOffer(offer.id)}
                >
                  Remove Offer {offer.offer_name}
                </button>
              ))}

              {!isCashAndCarryBigCustomer && <button
                className="checkout-btn Offer-btn"
                onClick={() => setOfferModalOpen(true)}
              >
                Apply Offer
              </button>}

              <button className="checkout-btn" onClick={handleCheckout}>
                Checkout
              </button>
            </div>
          </div>
        </div>
      </div>

      {/* Offer Modal */}
      <OfferModal
        isOpen={isOfferModalOpen}
        onClose={() => setOfferModalOpen(false)}
        onApplied={cartData}
      />
    </>
  );
};

export default CartSlide;
