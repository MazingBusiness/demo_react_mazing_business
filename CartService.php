<?php

namespace Modules\Cart\Http\Services;

use Exception;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use App\Utility\SendSMSUtility;

use App\Services\WhatsAppService;
use Illuminate\Support\Facades\Log;

use App\Services\StatementApiService;
use Modules\Saleszing\Http\Services\SaleszingService;

use Modules\Product\Entities\Warehouse;

use Modules\User\Entities\User;
use Modules\User\Entities\GoldUser;
use Modules\User\Entities\MCoin;
use Modules\User\Entities\AppliedMCoin;
use Modules\User\Entities\Address;
use Modules\User\Entities\Pincode;
use Modules\Cart\Entities\Cart;
use Modules\Cart\Entities\CartSaveForLater;
use Modules\Home\Entities\Upload;
use Modules\Product\Entities\CategoryGroup;
use Modules\Product\Entities\Category;
use Modules\Product\Entities\Product;
use Modules\Product\Entities\ProductsApi;
use Modules\Product\Entities\ProductWarehouse;
use Modules\Product\Entities\Brand;
use Modules\Product\Entities\Offer;
use Modules\Product\Entities\OfferProduct;
use Modules\Cart\Entities\CombinedOrder;
use Modules\User\Entities\RewardPointsOfUser;
use Modules\Cart\Entities\Order;
use Modules\Cart\Entities\OrderDetail;
use Modules\Cart\Entities\PaymentHistory;
use Modules\Cart\Entities\PaymentUrl;
use Modules\Cart\Entities\WebhookLog;
use Modules\Cart\Entities\Remark;
use Modules\Cart\Entities\PurchaseInvoice;
use Modules\Cart\Entities\PurchaseInvoiceDetail;
use Modules\Cart\Entities\DailyInstockMCoinAssignment;

use Modules\Cart\Entities\ManagerOfferProduct;
use Modules\Cart\Entities\ManagerRaceTrackOfferProduct;
use Modules\Cart\Entities\ManagerOffer;

use App\Services\PdfContentService;
use Modules\User\Http\Services\UserService;

use PDF;
use Illuminate\Support\Facades\Crypt;
use Carbon\Carbon;
class CartService
{
    protected User $user;
    private string $userAbsPath = "";
    private string $userRelPath = "";
    private string $documentAbsPath = "";
    protected $WhatsAppService;
    protected $statementApiService;
    protected $saleszingService;

    protected $serializer;
    //public function __construct(Serializer $serializer){
    public function __construct(StatementApiService $statementApiService, SaleszingService $saleszingService){

        $this->statementApiService = $statementApiService;
        $this->saleszingService = $saleszingService;
    }
    
    private function price_two_decimel($price){
        $truncated = floor($price * 100) / 100;
        return number_format($truncated, 2, '.', '');
    }

    private function cartUnitPriceForQuantity($product, int $quantity)
    {
        $bulkDiscountQty = (int) ($product->piece_by_carton ?? 0);

        if ($bulkDiscountQty > 0 && $quantity >= $bulkDiscountQty) {
            $price = home_bulk_discounted_price($product, false)['price'] ?? 0;
        } else {
            $price = home_discounted_price($product, false)['price'] ?? 0;
        }

        return (float) str_replace(',', '', (string) $price);
    }

    private function cartUnitPriceForQuantityAndUser($product, int $quantity, int $userId): float
    {
        if ((string) $userId !== '24185') {
            return $this->cartUnitPriceForQuantity($product, $quantity);
        }

        $product = $this->applyAliasProductPriceForCart($product, $userId);
        $user = User::find($userId);
        $discount = 20;

        if ($user && is_numeric($user->discount) && (float) $user->discount != 0) {
            $discount = (float) $user->discount;
        }

        $price = $this->normalizePrice($product->mrp ?? 0) * ((100 - $discount) / 100);
        $bulkDiscountQty = (int) ($product->piece_by_carton ?? 0);

        if ($bulkDiscountQty > 0 && $quantity >= $bulkDiscountQty) {
            $price = $price - (($price * 2) / 100);
        }

        return (float) $this->price_two_decimel($price);
    }

    private function normalizePrice($value): float
    {
        $price = preg_replace('/[^\d.]/', '', (string) $value);
        return is_numeric($price) ? (float) $price : 0;
    }

    private function hasActiveGoldUser(int $userId): bool
    {
        $today = Carbon::today('Asia/Kolkata')->toDateString();

        return GoldUser::where('user_id', $userId)
            ->where('status', 1)
            ->whereNotNull('valid_from')
            ->where('valid_from', '!=', '')
            ->whereNotNull('valid_to')
            ->where('valid_to', '!=', '')
            ->whereNotNull('token_m_coin')
            ->where('token_m_coin', '!=', '')
            ->whereNotNull('sales_target')
            ->where('sales_target', '!=', '')
            ->whereDate('valid_from', '<=', $today)
            ->whereDate('valid_to', '>=', $today)
            ->exists();
    }

    private function specialPriceMessage($product): string
    {
        $superPrice = $this->normalizePrice($product->super_price ?? 0);
        if ($superPrice <= 0) {
            return "";
        }

        $minOrderSuperPrice = (float) env('MIN_ORDER_SUPER_PRICE', 25000);
        $minimumQuantity = (int) ceil($minOrderSuperPrice / $superPrice);
        if($superPrice > $minOrderSuperPrice){
            $minimumQuantity = 2;
        }else{
            $minimumQuantity = max(1, $minimumQuantity);
        }
        return "Special price cannot be less than ₹ " . $this->price_two_decimel($superPrice) . ". Minimum quantity will be " . $minimumQuantity . " or more.";
    }

    private function applyAliasProductPriceForCart($product, int $userId)
    {
        if ((string) $userId !== '24185' || !$product || (string) ($product->is_reward_product ?? '0') === '1') {
            return $product;
        }

        $aliasPrimaryPartNo = trim((string) ($product->alias_primary_part_no ?? ''));
        $aliasMasterPartNo = $aliasPrimaryPartNo !== '' ? $aliasPrimaryPartNo : $product->part_no;

        if ($aliasMasterPartNo === '') {
            return $product;
        }

        $aliasProducts = Product::where('is_reward_product', '0')
            ->whereRaw("TRIM(products.mrp) REGEXP '[0-9]'")
            ->where(function ($q) use ($aliasMasterPartNo) {
                $q->where('products.part_no', $aliasMasterPartNo)
                    ->orWhere('products.alias_primary_part_no', $aliasMasterPartNo);
            })
            ->orderByRaw("CASE WHEN products.part_no = ? THEN 0 ELSE 1 END", [$aliasMasterPartNo])
            ->orderBy('products.id', 'ASC')
            ->get();

        if ($aliasProducts->isEmpty()) {
            return $product;
        }

        $aliasPartNos = $aliasProducts->pluck('part_no')->filter()->unique()->values();
        $apiStockPartNos = ProductsApi::whereIn('part_no', $aliasPartNos)
            ->where('closing_stock', '>', '0')
            ->distinct()
            ->pluck('part_no')
            ->flip();

        $apiStockAliasProducts = $aliasProducts->filter(function ($aliasProduct) use ($apiStockPartNos) {
            return $apiStockPartNos->has($aliasProduct->part_no);
        });

        $sellerStockAliasProducts = $aliasProducts->filter(function ($aliasProduct) {
            return (int) $aliasProduct->seller_stock === 1;
        });

        $priceSourceProducts = $apiStockAliasProducts->isNotEmpty()
            ? $apiStockAliasProducts
            : $sellerStockAliasProducts;

        $aliasMinProduct = $priceSourceProducts
            ->filter(function ($aliasProduct) {
                return $this->normalizePrice($aliasProduct->mrp) > 0;
            })
            ->sortBy(function ($aliasProduct) {
                return $this->normalizePrice($aliasProduct->mrp);
            })
            ->first();

        if ($aliasMinProduct) {
            $product->mrp = $aliasMinProduct->mrp;
            $product->current_stock = 1;
        }

        return $product;
    }

    /**
     * Get Cart
     *
     * @param array $request
     * @return array
     */
    public function cart($request) : array
    {
        try{
            $user = auth()->user();        
            $isActiveGoldUser = $this->hasActiveGoldUser((int) $user->id);
            $applied_offer_id = null; // Default value
            $offer_rewards = null;
            $earnMCoin = 0;
            $cartItems = Cart::with('product', 'product.category')
                ->where(function ($query) use ($user) {
                    $query->where('user_id', auth()->user()->id)
                        ->orWhere('customer_id', auth()->user()->id);
                })
                ->where('is_manager_41', '0')
                ->orderByRaw("CASE WHEN applied_offer_id IS NOT NULL AND applied_offer_id <> '' THEN 0 ELSE 1 END")
                ->orderBy('id', 'DESC')
                ->get();
            
            $getDrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'dr')->sum('coins');
            $getCrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'cr')->sum('coins');
            // Match the closing balance shown by UserService::mCoinStatement.
            $availableMCoinBalance = $getCrMCoinSum - $getDrMCoinSum;
            
            
            // Transform each cart item
            $cartItems->transform(function ($cartItem) use (&$earnMCoin, $isActiveGoldUser) {
                if ($cartItem->product AND $cartItem->product->is_reward_product != "1") {
                    $cartItem->product->special_price_message = $isActiveGoldUser
                        ? ''
                        : $this->specialPriceMessage($cartItem->product);

                    // Images
                    if ($cartItem->product->photos) {
                        $photoIds = explode(',', $cartItem->product->photos);

                        $cartItem->product->images = Upload::whereIn('id', $photoIds)
                            ->select('id', 'file_name')
                            ->get()
                            ->map(function ($image) {
                                $image->file_name = 'https://mazingbusiness.com/public/' . $image->file_name;
                                return $image;
                            });

                        $cartItem->product->fast_delivery_tag = ProductsApi::where('part_no', $cartItem->product->part_no)
                            ->where('closing_stock', '>', 0)
                            ->distinct()
                            ->exists() ? 1 : 0;
                    } else {
                        $cartItem->product->images = collect();
                        $cartItem->product->fast_delivery_tag = 0;
                    }

                    // M Coin calculation
                    $lineAmount = ceil($cartItem->price) * $cartItem->quantity;
                    if ($cartItem->product->current_stock === 1) {
                        $itemMCoin = $cartItem->product->c_instock_m_coin * $lineAmount;
                    } else {
                        $itemMCoin = $cartItem->product->c_m_coin * $lineAmount;
                    }
                    $cartItem->earn_m_coin = $itemMCoin; // optional per-item value
                    $earnMCoin += ceil($itemMCoin);
                }
                return $cartItem;
            });
            
            $cartSaveForLater = CartSaveForLater::with('product','product.category')->where('user_id', auth()->user()->id)->orWhere('customer_id',auth()->user()->id)->get();
            // Transform each cart item
            $cartSaveForLater->transform(function ($cartSaveForLater) {
                $product = $cartSaveForLater->product;

                if (!$product) {
                    return $cartSaveForLater;
                }

                $product->setAttribute('special_price_message', $this->specialPriceMessage($product));

                if ($product->photos) {
                    $photoIds = explode(',', $product->photos);
                    $images = Upload::whereIn('id', $photoIds)
                        ->select('id', 'file_name')
                        ->get()
                        ->map(function ($image) {
                            $image->file_name = 'https://mazingbusiness.com/public/' . $image->file_name;
                            return $image;
                        });
                } else {
                    $images = collect();
                }

                $product->setAttribute('images', $images);
                $cartSaveForLater->setRelation('product', $product);

                return $cartSaveForLater;
            });
            $cartSaveForLaterCategory = CartSaveForLater::with('category') ->where('user_id', auth()->user()->id) ->orWhere('customer_id', auth()->user()->id) ->selectRaw('category_id, COUNT(*) as product_count') ->groupBy('category_id')  ->get()
            ->map(function ($item) {
                return [
                    'category_id' => $item->category->id,
                    'category_name' => $item->category->name,
                    'product_count' => $item->product_count,
                ];
            });
            
            // Get Payble amount.
            $calculatePayableAmount = $this->calculatePayableAmount('database');
            // echo "<pre>"; print_r($calculatePayableAmount); die;
            $payableAmount = (float)number_format($calculatePayableAmount['payable_amount'],2,'.','');
            
            $cashAndCarryItemSubtotal = $calculatePayableAmount['cash_and_carry_item_subtotal'];
            $overdueAmount = $calculatePayableAmount['over_due_amount'];
            $normalItemSubtotal = $calculatePayableAmount['normal_item_subtotal'];
            $creditLimitExcessAmount = $calculatePayableAmount['credit_limit_excess_amount'] ?? 0;
            $otherItemSubtotal = $calculatePayableAmount['other_item_subtotal_amount'] ?? 0;
            // print_r($cartItems); die;
            $validOffersTemp = $this->checkValidOffer();            
            $validOffers = $validOffersTemp['offers'] ?? [];
            $achiveOfferArray = $validOffersTemp['achiveOfferArray'] ?? [];
            
            // foreach($cartItems as $key => $value){
            //     if($value['applied_offer_id'] != NULL OR $value['applied_offer_id']!= ""){
            //         $applied_offer_id[] = $value['applied_offer_id'];
            //     }
            //     $offer_rewards = ($offer_rewards == 0) ? $value['offer_rewards'] : $offer_rewards;
            //     $value['price'] = $this->price_two_decimel(ceil_price($value['price']));
            // }
            // $getOfferDetails="";
            // if($applied_offer_id != null){
            //     $getOfferDetails = Offer::where('id',$applied_offer_id)->get();
            // }
            $appliedOfferIds = [];
            foreach($cartItems as $key => $value){
                if($value['applied_offer_id'] !== NULL && $value['applied_offer_id'] !== ""){
                    $appliedOfferIds[] = $value['applied_offer_id'];
                }
                $offer_rewards = ($offer_rewards == 0) ? $value['offer_rewards'] : $offer_rewards;
                $value['price'] = $this->price_two_decimel(ceil_price($value['price']));
            }
            $applied_offer_id = array_values(array_unique($appliedOfferIds));
            $getOfferDetails = collect();
            if(!empty($applied_offer_id)){
                $getOfferDetails = Offer::whereIn('id', $applied_offer_id)->get();
            }              


            // -------------------------------- Conveince Fee ------------------------------
            $conveince_fee = 0;
            $conveince_fee_percentage = 0;
            // if($normalItemSubtotal <= 10000){
            //     $conveince_fee = ($normalItemSubtotal * 10)/100;
            //     $conveince_fee_percentage = 10;
            // }elseif($normalItemSubtotal >= 10000 AND $normalItemSubtotal <= 20000){
            //     $conveince_fee = ($normalItemSubtotal * 7)/100;
            //     $conveince_fee_percentage = 7;
            // }elseif($normalItemSubtotal >= 20000 AND $normalItemSubtotal <= 30000){
            //     $conveince_fee = ($normalItemSubtotal * 5)/100;
            //     $conveince_fee_percentage = 5;
            // }
            
            if($normalItemSubtotal <= 20000){
                $conveince_fee = ($normalItemSubtotal * 5)/100;
                $conveince_fee_percentage = 5;
            }

            $getAppliedCoins = AppliedMCoin::where('user_id', auth()->user()->id)->first();
            $appliedMCoinBalanceInInr = 0;
            $coins = 0;
            if($getAppliedCoins){
                $appliedMCoinBalanceInInr = number_format((float)$getAppliedCoins->coins / (float)config('app.m_coin_redeem_point'),2);
                $coins = $getAppliedCoins->coins;
            }

            $response =['res' => true, 'cart_item' => $cartItems, 'applied_offer_id' => $applied_offer_id, 'offerDetails' => $getOfferDetails, 'offer_rewards' => $offer_rewards, 'valid_offers' => $validOffers, 'achive_offer_array' => $achiveOfferArray, 'payable_amount' => $payableAmount, 'payable_breakdown' => ['cash_and_carry_amount' => $cashAndCarryItemSubtotal, 'other_item_subtotal_amount' => $otherItemSubtotal, 'overdue_amount' => $overdueAmount, 'credit_limit_excess_amount' => $creditLimitExcessAmount - $otherItemSubtotal], 'no_credit_item_total_amount' => $cashAndCarryItemSubtotal, 'other_item_total_amount' => price_less_than_50(($normalItemSubtotal - $cashAndCarryItemSubtotal),false), 'cart_sub_total_amount' => price_less_than_50($normalItemSubtotal,false),'conveince_fee' => price_less_than_50($conveince_fee,false),'conveince_fee_percentage' => $conveince_fee_percentage, 'over_due_amount' => $overdueAmount, 'save_for_later' => $cartSaveForLater, 'save_for_later_category' => $cartSaveForLaterCategory, 'availableMCoinBalance' => ceil($availableMCoinBalance),'appliedCoins' => $coins, 'appliedMCoinBalanceInInr' => $appliedMCoinBalanceInInr, 'earnMCoin' => ceil($earnMCoin), 'm_coin_redeem_point' => config('app.m_coin_redeem_point')];


        } catch (Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;
    }

    /**
     * Add To Cart
     *
     * @param array $request
     * @return array
     */
    public function addToCart(array $request) : array
    {
        try{
            $user = auth()->user();
            $userId = auth()->user()->id;
            // $discount = $user->discount==""?0:$user->discount;
            $discount = (!is_numeric($user->discount) || $user->discount === '' || $user->discount === null) ? 22 : $user->discount; // Ths is request for Amir Sir on 20-05-2025
            if ((string) $userId === '24185' && (!is_numeric($user->discount) || (float) $user->discount == 0)) {
                $discount = 20;
            }
            $data = array();
            $product = Product::where('id',$request['product_id'])->with('stocks')->first();
            $product = $this->applyAliasProductPriceForCart($product, (int) $userId);
            $quantity = max(1, (int) ($request['quantity'] ?? 1));
            $isActiveGoldUser = $this->hasActiveGoldUser((int) $userId);
            $superPrice = $this->normalizePrice($product->super_price ?? 0);
            $configuredGoldQty = (int) ($product->quantity_per_carton ?? 0);
            $goldMinimumQty = $configuredGoldQty > 0
                ? $configuredGoldQty
                : ($superPrice > 0 ? (int) ceil(10000 / $superPrice) : 0);
            $qualifiesForGoldPrice = $isActiveGoldUser
                && $superPrice > 0
                && $goldMinimumQty > 0
                && $quantity >= $goldMinimumQty;
            $price = '0.00';

            $getDrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'dr')->sum('coins');
            $getCrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'cr')->sum('coins');
            $getRewardProductFromCart = Cart::with('product')
                ->whereHas('product', function ($q) {
                    $q->where('is_reward_product', "1");
                })
                ->get();
            $totalRedeemMCoin = $getRewardProductFromCart->sum(function ($cart) {
                return (float) ($cart->product->redeem_m_coin ?? 0);
            });

            $availableMCoinBalance = ($getCrMCoinSum - $getDrMCoinSum) - $totalRedeemMCoin;

            if($product->is_reward_product == "1" AND $product->redeem_m_coin > $availableMCoinBalance){
                $response =['res' => false,'msg' => 'You do not have sufficient mCoins.'];
            }else{
                $data['user_id'] = auth()->user()->id;
                $data['owner_id']   = auth()->user()->id;
                $data['product_id'] = $product->id;
                $data['owner_id']   = $product->user_id;
                $data['variation']   = $product->slug;
                if($product->is_reward_product == "1"){
                    $price = "1.00";
                }elseif($request['type'] == "piece"){
                    $price = $product->mrp * ((100 - $discount) / 100);
                    // $price        = (float) (home_discounted_price($product, false, $userId)['price']);
                    // $updatedPrice = ((string) $userId === '24185')
                    //     ? (float) $price
                    //     : (float) product_price_with_qty_condition($product, $userId, $request['quantity']);
                    $updatedPrice = (float) product_price_with_qty_condition($product, $userId, $quantity);
                        
                    // Threshold logic
                    $target       = (float) env('SPECIAL_DISCOUNT_AMOUNT', 5000);     // e.g. ₹5,000
                    $spPercentage = (float) env('SPECIAL_DISCOUNT_PERCENTAGE', 3);    // kept if you use it later
                    $subtotal = $price * $quantity;
                    // $increasePriceText = ($subtotal < $target)
                    //     ? "Make product's total value ₹{$target} or more and get normal price."
                    //     : "";
                    $product = product_min_qty($product, $userId);
                    // Includes regular quantity pricing and, when qualified,
                    // the Gold user's Super Price.
                    $price = $updatedPrice;
                }elseif($request['type'] == "bulk"){
                    $price = $product->mrp * ((100 - $discount) / 100);
                    $price = $this->price_two_decimel($price - (($price * 2) / 100));
                }

                // Gold users receive Super Price only at the configured carton
                // quantity, or the ₹10,000/Super Price fallback quantity.
                if ($qualifiesForGoldPrice) {
                    $price = $superPrice;
                }
                // echo "<pre>"; print_r($data); die;
                $data['price']= $this->price_two_decimel($price);
                $data['quantity']= $quantity;
                $data['tax']= 0;
                $data['shipping_cost']= 0;
                $data['product_referral_code'] = null;
                // $data['cash_on_delivery']= $product->cash_on_delivery;
                $data['cash_and_carry_item']= (string)$product->cash_and_carry_item;
                // $data['digital']= $product->digital;
                
                // echo "<pre>"; print_r($data); die;
                $getCartData = Cart::where('product_id', $product->id)
                ->where(function ($query) use ($user) {
                    $query->where('user_id', auth()->user()->id)
                        ->orWhere('customer_id', auth()->user()->id);
                })->where('is_manager_41', '0')->first();

                if($getCartData !== NULL){
                    $getCartData->price = $price;
                    $getCartData->quantity = $quantity;
                    $getCartData->save();
                }else{
                    Cart::create($data);
                }           
                $response =['res' => true,'msg' => 'Successfully Added in cart'];
            }           
        } catch (Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;
    }

    /**
     * Update Cart Quantity
     *
     * @param array $request
     * @return array
     */
    // public function updateQuantity($request) : array
    // {
    //     try{
    //         $user = auth()->user();
    //         $getCartData = Cart::where('id', $request->id)->where('is_manager_41', '0')->first();

    //         $product = Product::find($getCartData->product_id);
    //         if($product->is_reward_product == "1" AND $request->quantity > 0){
    //             $qty    = 1;
    //         }else{
    //             $qty    = (int) $request->quantity;
    //         }
            
    //         $userId = (int) $user->id;
    //         $useAliasProductLogic = ((string) $userId === '24185');
    //         $price = $this->cartUnitPriceForQuantityAndUser($product, $qty, $userId);
    //         $bulkDiscountQty = (int) ($product->piece_by_carton ?? 0);
    //         // Threshold logic
    //         $target       = (float) env('SPECIAL_DISCOUNT_AMOUNT', 5000);     // e.g. ₹5,000
    //         $spPercentage = (float) env('SPECIAL_DISCOUNT_PERCENTAGE', 3);    // kept if you use it later
    //         $subtotal = $price * $qty;
    //         // $increasePriceText = ($subtotal < $target)
    //         //     ? "Make product's total value ₹{$target} or more and get normal price."
    //         //     : "";
    //         if ($useAliasProductLogic) {
    //             $product = $this->applyAliasProductPriceForCart($product, $userId);
    //             $product = product_min_qty_alias_price($product, $userId);
    //         } else {
    //             $product = product_min_qty($product, $userId);
    //         }
    //         $increasePriceText = ($bulkDiscountQty > 0 && $qty < $bulkDiscountQty)
    //         ? "ALERT : Price increase due to quantity {$qty} pices. For bulk discount price buy {$bulkDiscountQty} or more."
    //         : "";
    //         // echo $increasePriceText; die;
    //         if($getCartData != NULL AND $request->quantity > 0){
    //             $cartItem = Cart::findOrFail($request->id);
    //             $quantity = $qty;
    //             $product = Product::find($cartItem->product_id);
    //             $price = $this->cartUnitPriceForQuantityAndUser($product, $quantity, $userId);

    //             if ($cartItem['id'] == $request->id) {
    //                 // If offer already applied  
    //                 if($cartItem['applied_offer_id'] != "" OR $cartItem['applied_offer_id'] != NULL){
    //                     $currentDate = now();
    //                     $appliedOffer = Offer::with('offerProducts')
    //                         ->where('status', 1)
    //                         ->whereDate('offer_validity_start', '<=', $currentDate)
    //                         ->whereDate('offer_validity_end', '>=', $currentDate)
    //                         ->where('id', $cartItem['applied_offer_id'])->first();
    //                     // If offer is valid then.
    //                     if ($appliedOffer !== NULL){                        
    //                         $offerProducts = $appliedOffer->offerProducts;
    //                         foreach($offerProducts as $opKey=>$opValue){
    //                             // If valid offer
    //                             if($appliedOffer->offer_type == 2){
                                    
    //                                 $cartItems = Cart::where(function ($query) {
    //                                     $query->where('user_id', auth()->user()->id)
    //                                         ->orWhere('customer_id', auth()->user()->id);
    //                                 })
    //                                 ->where('applied_offer_id', $cartItem['applied_offer_id'])
    //                                 ->get(['product_id', 'quantity', 'price'])
    //                                 ->groupBy('product_id');
                    
    //                                 // Prepare product IDs and quantities from the cart
    //                                 $cartProductIds = $cartItems->keys()->toArray();                                
    //                                 // Sum quantities for each product
    //                                 $cartQuantities = $cartItems->mapWithKeys(function ($items, $productId) {
    //                                     return [$productId => $items->sum('quantity')];
    //                                 })->toArray();

    //                                 // Prepare prices for each product (assuming all prices for a given product are the same)
    //                                 $cartItemPrice = $cartItems->mapWithKeys(function ($items, $productId) {
    //                                     return [$productId => $items->first()->price * $items->sum('quantity')]; // Use the price of the first item in the group
    //                                 })->toArray();

    //                                 // echo "<pre>";print_r($cartItemPrice);die;

    //                                 $c_offer_price_calculate = 0 ;
    //                                 foreach($cartQuantities as $cqKey=>$cqValue){
    //                                     $c_product = Product::find($cqKey);
    //                                     $c_price = $this->cartUnitPriceForQuantityAndUser($c_product, (int) $cqValue, $userId);
    //                                     if((int) $cqKey === (int) $cartItem->product_id){
    //                                         $c_offer_price_calculate += $c_price * $quantity;
    //                                     }else{
    //                                         $c_offer_price_calculate += $c_price * $cqValue;
    //                                     }                                    
    //                                 }
    //                                 // echo '@'.$appliedOffer->offer_value.'----'.$c_offer_price_calculate;
    //                                 if(!empty($cartItems)){
    //                                     if($appliedOffer->offer_value > $c_offer_price_calculate){
    //                                         $this->removeOfferFromTable($cartItem['applied_offer_id']);                                    
    //                                         $cartItem->applied_offer_id = null;
    //                                         $cartItem->price = $price;
    //                                         $cartItem['quantity'] = $qty;
    //                                         $cartItem->save(); 
    //                                     }else{
    //                                         $cartItem['quantity'] = $qty;
    //                                         $cartItem->price = $price;
    //                                         $cartItem->save();
    //                                     }
    //                                 }else{
    //                                     $cartItem->price = $c_price;
    //                                     $cartItem['quantity'] = $qty;
    //                                     $cartItem->save();
    //                                 }
                                    
    //                             }else{
                                    
    //                                 if($quantity < $opValue->min_qty AND $opValue->product_id == $product->id){ 
    //                                     $this->removeOfferFromTable($cartItem['applied_offer_id']);
    //                                     $cartItem['quantity'] = $qty;
    //                                     $cartItem->applied_offer_id = null;
    //                                     $cartItem->price = $price;
    //                                     $cartItem->save();                                
    //                                 }else{
    //                                     $cartItem['quantity'] = $qty;
    //                                     // $cartItem->applied_offer_id = null;
    //                                     // if($opValue->discount_type == 'percent'){
    //                                     //     $price = $price * ((100 - $opValue->offer_discount_percent) / 100);
    //                                     // }else{
    //                                     //     $price = $opValue->offer_price;
    //                                     // }
    //                                     $cartItem->price = $price;
    //                                     $cartItem->save(); 
    //                                 } 
    //                             }                                
    //                         }
    //                         $cartProduct = Cart::where(function ($query) use ($opValue) {
    //                             $query->where('user_id', auth()->user()->id)
    //                                 ->orWhere('customer_id', auth()->user()->id);
    //                         })->where('applied_offer_id', $cartItem['applied_offer_id'])->where('complementary_item', '1')->delete();
    //                     }else{
    //                         // Offer Didn't get or not valid then remove the offer from all products if already have.
    //                         $offerProducts = $appliedOffer->offerProducts;            
    //                         foreach($offerProducts as $opKey=>$opValue){
    //                             $cartProduct = Cart::where(function ($query) use ($opValue) {
    //                                 $query->where('user_id', auth()->user()->id)
    //                                     ->orWhere('customer_id', auth()->user()->id);
    //                             })->where('product_id', $opValue->product_id)->first();
                                
    //                             // $product = Product::where('id',$opValue->product_id)->first();
    //                             // $price = $product->mrp * ((100 - $user->discount) / 100);
    //                             $cartProduct->quantity = $qty;
    //                             $cartProduct->applied_offer_id = null;
    //                             $cartProduct->price = $price;
    //                             $cartProduct->save();
    //                         }
    //                         $cartProduct = Cart::where(function ($query) use ($opValue) {
    //                             $query->where('user_id', auth()->user()->id)
    //                                 ->orWhere('customer_id', auth()->user()->id);
    //                         })->where('applied_offer_id', $cartItem['applied_offer_id'])->where('complementary_item', '1')->delete();
    //                     }              
    //                 }else{
    //                     // echo "hello2"; die;
    //                     $cartItem['quantity'] = $qty;
    //                     $cartItem['price'] = $price;
    //                     $cartItem->save();
    //                 }
    //             }
    //             // $getCartData->quantity = $qty;
    //             // $getCartData->save();
    //             $response =['res' => true, 'increasePriceText' => $increasePriceText,'msg' => 'Successfully Update'];
    //         }else if($getCartData != NULL AND $request->quantity <= 0){
    //             $currentDate = date('Y-m-d');
    //             if($getCartData->applied_offer_id != "" OR $getCartData->applied_offer_id != NULL){
    //                 $cartItem = Cart::findOrFail($request->id);
    //                 $appliedOffer = Offer::with('offerProducts')
    //                         ->where('status', 1)
    //                         ->whereDate('offer_validity_start', '<=', $currentDate)
    //                         ->whereDate('offer_validity_end', '>=', $currentDate)
    //                         ->where('id', $cartItem['applied_offer_id'])->first();
                    
    //                 // Offer Didn't get or not valid then remove the offer from all products if already have.
    //                 $offerProducts = $appliedOffer->offerProducts;            
    //                 foreach($offerProducts as $opKey=>$opValue){
    //                     $cartProduct = Cart::where(function ($query) use ($opValue) {
    //                         $query->where('user_id', auth()->user()->id)
    //                             ->orWhere('customer_id', auth()->user()->id);
    //                     })->where('product_id', $opValue->product_id)->first();
    //                     $product = Product::find($cartProduct->product_id);
    //                     $price = $this->cartUnitPriceForQuantityAndUser($product, (int) $cartProduct->quantity, $userId);
                        
    //                     // $product = Product::where('id',$opValue->product_id)->first();
    //                     // $price = $product->mrp * ((100 - $user->discount) / 100);
    //                     // $cartProduct->quantity = $qty;
    //                     $cartProduct->applied_offer_id = null;
    //                     $cartProduct->price = $price;
    //                     $cartProduct->save();
    //                 }
    //                 $cartProduct = Cart::where(function ($query) use ($opValue) {
    //                     $query->where('user_id', auth()->user()->id)
    //                         ->orWhere('customer_id', auth()->user()->id);
    //                 })->where('applied_offer_id', $cartItem['applied_offer_id'])->where('complementary_item', '1')->delete();
    //             }
    //             $getCartData->delete();
    //             $response =['res' => true, 'increasePriceText' => $increasePriceText,'msg' => 'Successfully Deleted' ];
    //         }else{
    //             $response =['res' => false, 'msg' => 'Something went wrong.' ];
    //         }
    //     } catch (Exception $e) {
    //         $errorCode = $e->getCode();
    //         if ($errorCode == 23000) {
    //             $errorMessage = __("direct link already exists");
    //         } else {
    //             $errorMessage = $e->getMessage();//"something went wrong, please try again";
    //         }
    //         $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
    //     }
        
    //     return $response;
    // }

    public function updateQuantity($request) : array
    {
        try{
            $user = auth()->user();
            $getCartData = Cart::where('id', $request->id)->where('is_manager_41', '0')->first();

            $product = Product::find($getCartData->product_id);
            if($product->is_reward_product == "1" AND $request->quantity > 0){
                $qty    = 1;
            }else{
                $qty    = (int) $request->quantity;
            }
            
            $userId = (int) $user->id;
            $useAliasProductLogic = ((string) $userId === '24185');
            $isActiveGoldUser = $this->hasActiveGoldUser($userId);
            $superPrice = $this->normalizePrice($product->super_price ?? 0);
            $configuredGoldQty = (int) ($product->quantity_per_carton ?? 0);
            $goldMinimumQty = $configuredGoldQty > 0
                ? $configuredGoldQty
                : ($superPrice > 0 ? (int) ceil(10000 / $superPrice) : 0);
            $price = (float) product_price_with_qty_condition($product, $userId, $qty);
            if ($isActiveGoldUser && $superPrice > 0 && $goldMinimumQty > 0 && $qty >= $goldMinimumQty) {
                $price = $superPrice;
            }
            $bulkDiscountQty = (int) ($product->piece_by_carton ?? 0);
            $staffUserTitle = strtolower(trim((string) ($request->staffUserTitle ?? $request->staff_user_title ?? '')));
            // Threshold logic
            $target       = (float) env('SPECIAL_DISCOUNT_AMOUNT', 5000);     // e.g. ₹5,000
            $spPercentage = (float) env('SPECIAL_DISCOUNT_PERCENTAGE', 3);    // kept if you use it later
            $subtotal = $price * $qty;
            // $increasePriceText = ($subtotal < $target)
            //     ? "Make product's total value ₹{$target} or more and get normal price."
            //     : "";
            if ($useAliasProductLogic) {
                $product = $this->applyAliasProductPriceForCart($product, $userId);
                $product = product_min_qty_alias_price($product, $userId);
            } else {
                $product = product_min_qty($product, $userId);
            }
            $increasePriceText = ($bulkDiscountQty > 0 && $qty < $bulkDiscountQty)
            ? "ALERT : Price increase due to quantity {$qty} pices. For bulk discount price buy {$bulkDiscountQty} or more."
            : "";
            // echo $increasePriceText; die;
            if($getCartData != NULL AND $request->quantity > 0){
                $cartItem = Cart::findOrFail($request->id);
                $quantity = $qty;
                $product = Product::find($cartItem->product_id);
                $price = (float) product_price_with_qty_condition($product, $userId, $quantity);
                if ($isActiveGoldUser && $superPrice > 0 && $goldMinimumQty > 0 && $quantity >= $goldMinimumQty) {
                    $price = $superPrice;
                }
                if ($staffUserTitle === 'manager') {
                    $cartPrice = $this->normalizePrice($cartItem->price ?? 0);
                    $minOrderSuperPrice = (float) env('MIN_ORDER_SUPER_PRICE', 25000);

                    if($cartPrice > $minOrderSuperPrice){

                    }else{
                        if ($cartPrice > 0 && ($cartPrice * $quantity) >= $minOrderSuperPrice) {
                            $price = $cartPrice;
                        }
                    }
                }

                if ($cartItem['id'] == $request->id) {
                    // If offer already applied  
                    if($cartItem['applied_offer_id'] != "" OR $cartItem['applied_offer_id'] != NULL){
                        $currentDate = now();
                        $appliedOffer = Offer::with('offerProducts')
                            ->where('status', 1)
                            ->whereDate('offer_validity_start', '<=', $currentDate)
                            ->whereDate('offer_validity_end', '>=', $currentDate)
                            ->where('id', $cartItem['applied_offer_id'])->first();
                        // If offer is valid then.
                        if ($appliedOffer !== NULL){                        
                            $offerProducts = $appliedOffer->offerProducts;
                            foreach($offerProducts as $opKey=>$opValue){
                                // If valid offer
                                if($appliedOffer->offer_type == 2){
                                    
                                    $cartItems = Cart::where(function ($query) {
                                        $query->where('user_id', auth()->user()->id)
                                            ->orWhere('customer_id', auth()->user()->id);
                                    })
                                    ->where('applied_offer_id', $cartItem['applied_offer_id'])
                                    ->get(['product_id', 'quantity', 'price'])
                                    ->groupBy('product_id');
                    
                                    // Prepare product IDs and quantities from the cart
                                    $cartProductIds = $cartItems->keys()->toArray();                                
                                    // Sum quantities for each product
                                    $cartQuantities = $cartItems->mapWithKeys(function ($items, $productId) {
                                        return [$productId => $items->sum('quantity')];
                                    })->toArray();

                                    // Prepare prices for each product (assuming all prices for a given product are the same)
                                    $cartItemPrice = $cartItems->mapWithKeys(function ($items, $productId) {
                                        return [$productId => $items->first()->price * $items->sum('quantity')]; // Use the price of the first item in the group
                                    })->toArray();

                                    // echo "<pre>";print_r($cartItemPrice);die;

                                    $c_offer_price_calculate = 0 ;
                                    foreach($cartQuantities as $cqKey=>$cqValue){
                                        $c_product = Product::find($cqKey);
                                        $c_price = $this->cartUnitPriceForQuantityAndUser($c_product, (int) $cqValue, $userId);
                                        if((int) $cqKey === (int) $cartItem->product_id){
                                            $c_offer_price_calculate += $c_price * $quantity;
                                        }else{
                                            $c_offer_price_calculate += $c_price * $cqValue;
                                        }                                    
                                    }
                                    // echo '@'.$appliedOffer->offer_value.'----'.$c_offer_price_calculate;
                                    if(!empty($cartItems)){
                                        if($appliedOffer->offer_value > $c_offer_price_calculate){
                                            $this->removeOfferFromTable($cartItem['applied_offer_id']);                                    
                                            $cartItem->applied_offer_id = null;
                                            $cartItem->price = $price;
                                            $cartItem['quantity'] = $qty;
                                            $cartItem->save(); 
                                        }else{
                                            $cartItem['quantity'] = $qty;
                                            $cartItem->price = $price;
                                            $cartItem->save();
                                        }
                                    }else{
                                        $cartItem->price = $c_price;
                                        $cartItem['quantity'] = $qty;
                                        $cartItem->save();
                                    }
                                    
                                }else{
                                    
                                    if($quantity < $opValue->min_qty AND $opValue->product_id == $product->id){ 
                                        $this->removeOfferFromTable($cartItem['applied_offer_id']);
                                        $cartItem['quantity'] = $qty;
                                        $cartItem->applied_offer_id = null;
                                        $cartItem->price = $price;
                                        $cartItem->save();                                
                                    }else{
                                        $cartItem['quantity'] = $qty;
                                        // $cartItem->applied_offer_id = null;
                                        // if($opValue->discount_type == 'percent'){
                                        //     $price = $price * ((100 - $opValue->offer_discount_percent) / 100);
                                        // }else{
                                        //     $price = $opValue->offer_price;
                                        // }
                                        $cartItem->price = $price;
                                        $cartItem->save(); 
                                    } 
                                }                                
                            }
                            $cartProduct = Cart::where(function ($query) use ($opValue) {
                                $query->where('user_id', auth()->user()->id)
                                    ->orWhere('customer_id', auth()->user()->id);
                            })->where('applied_offer_id', $cartItem['applied_offer_id'])->where('complementary_item', '1')->delete();
                        }else{
                            // Offer Didn't get or not valid then remove the offer from all products if already have.
                            $offerProducts = $appliedOffer->offerProducts;            
                            foreach($offerProducts as $opKey=>$opValue){
                                $cartProduct = Cart::where(function ($query) use ($opValue) {
                                    $query->where('user_id', auth()->user()->id)
                                        ->orWhere('customer_id', auth()->user()->id);
                                })->where('product_id', $opValue->product_id)->first();
                                
                                // $product = Product::where('id',$opValue->product_id)->first();
                                // $price = $product->mrp * ((100 - $user->discount) / 100);
                                $cartProduct->quantity = $qty;
                                $cartProduct->applied_offer_id = null;
                                $cartProduct->price = $price;
                                $cartProduct->save();
                            }
                            $cartProduct = Cart::where(function ($query) use ($opValue) {
                                $query->where('user_id', auth()->user()->id)
                                    ->orWhere('customer_id', auth()->user()->id);
                            })->where('applied_offer_id', $cartItem['applied_offer_id'])->where('complementary_item', '1')->delete();
                        }              
                    }else{
                        // echo "hello2"; die;
                        $cartItem['quantity'] = $qty;
                        $cartItem['price'] = $price;
                        $cartItem->save();
                    }
                }
                // $getCartData->quantity = $qty;
                // $getCartData->save();
                $updatedUnitPrice = $this->price_two_decimel(
                    $this->normalizePrice($cartItem->price ?? $price)
                );
                $response =[
                    'res' => true,
                    'increasePriceText' => $increasePriceText,
                    'price' => $updatedUnitPrice,
                    'discount_price' => $updatedUnitPrice,
                    'msg' => 'Successfully Update',
                ];
            }else if($getCartData != NULL AND $request->quantity <= 0){
                $currentDate = date('Y-m-d');
                if($getCartData->applied_offer_id != "" OR $getCartData->applied_offer_id != NULL){
                    $cartItem = Cart::findOrFail($request->id);
                    $appliedOffer = Offer::with('offerProducts')
                            ->where('status', 1)
                            ->whereDate('offer_validity_start', '<=', $currentDate)
                            ->whereDate('offer_validity_end', '>=', $currentDate)
                            ->where('id', $cartItem['applied_offer_id'])->first();
                    
                    // Offer Didn't get or not valid then remove the offer from all products if already have.
                    $offerProducts = $appliedOffer->offerProducts;            
                    foreach($offerProducts as $opKey=>$opValue){
                        $cartProduct = Cart::where(function ($query) use ($opValue) {
                            $query->where('user_id', auth()->user()->id)
                                ->orWhere('customer_id', auth()->user()->id);
                        })->where('product_id', $opValue->product_id)->first();
                        $product = Product::find($cartProduct->product_id);
                        $price = $this->cartUnitPriceForQuantityAndUser($product, (int) $cartProduct->quantity, $userId);
                        
                        // $product = Product::where('id',$opValue->product_id)->first();
                        // $price = $product->mrp * ((100 - $user->discount) / 100);
                        // $cartProduct->quantity = $qty;
                        $cartProduct->applied_offer_id = null;
                        $cartProduct->price = $price;
                        $cartProduct->save();
                    }
                    $cartProduct = Cart::where(function ($query) use ($opValue) {
                        $query->where('user_id', auth()->user()->id)
                            ->orWhere('customer_id', auth()->user()->id);
                    })->where('applied_offer_id', $cartItem['applied_offer_id'])->where('complementary_item', '1')->delete();
                }
                $getCartData->delete();
                $response =['res' => true, 'increasePriceText' => $increasePriceText,'msg' => 'Successfully Deleted' ];
            }else{
                $response =['res' => false, 'msg' => 'Something went wrong.' ];
            }
        } catch (Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        
        return $response;
    }

    /**
     * Update Cart price
     *
     * @param array $request
     * @return array
     */
    public function updatePrice($request): array
    {
        try {
            $cart = Cart::with('product')->where('id', $request->id)
                ->where('is_manager_41', '0')
                ->first();

            if (!$cart) {
                return ['res' => false, 'msg' => 'Cart item not found.'];
            }

            if ($cart->applied_offer_id !== null) {
                $currentDate = now()->toDateString();
                
                $offer = Offer::with('offerProducts')
                    ->where('status', 1)
                    ->whereDate('offer_validity_start', '<=', $currentDate)
                    ->whereDate('offer_validity_end', '>=', $currentDate)
                    ->where('id', $cart->applied_offer_id)
                    ->first();

                if ($offer) {
                    $matchedOfferProduct = $offer->offerProducts
                        ->where('product_id', $cart->product_id)
                        ->first();
                    
                    if ($matchedOfferProduct && $request->price < $matchedOfferProduct->offer_price) {
                        $cart->applied_offer_id = null;
                    }
                }
            }
            
            if($cart->product->is_reward_product == "1"){
                $cart->price = "1.00";
            }else{
                $cart->price = $request->price;
            }
            $cart->save();

            return ['res' => true, 'msg' => 'Price had updated.'];
        } catch (\Throwable $e) {
            return ['res' => false, 'msg' => $e->getMessage(), 'data' => $e->getCode()];
        }
    }

    public function updateCartItemPriceWithSuperPrice($request): array
    {
        try {
            $user = auth()->user();
            $cart = Cart::with('product')
                ->where('id', $request->id)
                ->where('is_manager_41', '0')
                ->where(function ($query) use ($user) {
                    $query->where('user_id', $user->id)
                        ->orWhere('customer_id', $user->id);
                })
                ->first();

            if (!$cart) {
                return ['res' => false, 'msg' => 'Cart item not found.'];
            }

            $product = $cart->product ?: Product::find($cart->product_id);
            if (!$product) {
                return ['res' => false, 'msg' => 'Product not found.'];
            }

            if ((string) ($product->is_reward_product ?? '0') === '1') {
                return ['res' => false, 'msg' => 'Reward product price is not editable.'];
            }

            $requestedPrice = $this->normalizePrice($request->price ?? 0);
            if ($requestedPrice <= 0) {
                return ['res' => false, 'msg' => 'Enter valid price.'];
            }

            if (($product->super_price ?? null) === null || trim((string) $product->super_price) === '') {
                return ['res' => false, 'msg' => 'Super price is not available. Price is not editable.'];
            }

            $superPrice = $this->normalizePrice($product->super_price);
            if ($superPrice <= 0) {
                return ['res' => false, 'msg' => 'Super price is not available. Price is not editable.'];
            }

            $userId = (int) $user->id;
            $normalPrice = $this->cartUnitPriceForQuantityAndUser($product, 1, $userId);
            $normalPrice = $this->normalizePrice($normalPrice);

            if ($normalPrice <= 0) {
                return ['res' => false, 'msg' => 'Normal discount price is not available.'];
            }

            if ($requestedPrice < $superPrice) {
                return [
                    'res' => false,
                    'msg' => 'Price should not be less than super price.',
                    'normal_price' => $this->price_two_decimel($normalPrice),
                    'super_price' => $this->price_two_decimel($superPrice),
                ];
            }

            $quantity = (int) ($cart->quantity ?? 1);
            $quantity = $quantity > 0 ? $quantity : 1;
            $minimumOrderValue = (float) env('MIN_ORDER_SUPER_PRICE', 25000);
            $suggestedQty = 0;
            $conditionApplied = false;

            

            if ($requestedPrice < $normalPrice) {

                if($requestedPrice > $minimumOrderValue){
                    $suggestedQty = 2;
                }else{
                    $suggestedQty = (int) ceil($minimumOrderValue / $requestedPrice);
                    $suggestedQty = max(1, $suggestedQty);
                }
                if ($quantity < $suggestedQty) {
                    $quantity = $suggestedQty;
                    $conditionApplied = true;
                }
            }

            if ($cart->applied_offer_id !== null) {
                $appliedOfferId = $cart->applied_offer_id;
                $cart->applied_offer_id = null;
                $cart->offer_rewards = null;
                Cart::where('applied_offer_id', $appliedOfferId)
                    ->where('complementary_item', '1')
                    ->where('is_manager_41', '0')
                    ->where(function ($query) use ($user) {
                        $query->where('user_id', $user->id)
                            ->orWhere('customer_id', $user->id);
                    })
                    ->delete();
            }

            $cart->price = $this->price_two_decimel($requestedPrice);
            $cart->quantity = $quantity;

            if (Schema::hasColumn('carts', 'editable_price')) {
                $cart->editable_price = $this->price_two_decimel($requestedPrice);
            }

            $cart->save();

            $msg = 'Price had updated.';
            if ($conditionApplied) {
                $msg .= " Minimum Order Value: ₹" . number_format($minimumOrderValue, 0) . " applied. Quantity updated to {$quantity}.";
            } elseif ($requestedPrice >= $normalPrice) {
                $msg .= ' Price is greater than or equal to normal discount price, minimum order value condition was not applied.';
            }

            return [
                'res' => true,
                'msg' => $msg,
                'price' => $this->price_two_decimel($requestedPrice),
                'quantity' => $quantity,
                'suggested_qty' => $suggestedQty,
                'minimum_order_value' => $minimumOrderValue,
                'normal_price' => $this->price_two_decimel($normalPrice),
                'super_price' => $this->price_two_decimel($superPrice),
                'condition_applied' => $conditionApplied,
            ];
        } catch (\Throwable $e) {
            return ['res' => false, 'msg' => $e->getMessage(), 'data' => $e->getCode()];
        }
    }



    public function updateSaveForLater($request): array
    {
        $getCartData = CartSaveForLater::where('id', $request->id)->delete();
        $response =['res' => true,'msg' => 'Successfully Deleted' ];
        return $response;
    }

    /**
     * Delete All No Credit Item
     *
     * @param array $request
     * @return array
     */
    public function deleteAllNoCreditItem($request) : array
    {
        try{
            $user = auth()->user();
            $getCartData = Cart::where('cash_and_carry_item', '1')->where('is_manager_41', '0')
                ->where(function ($query) use ($user) {
                    $query->where('user_id', auth()->user()->id)
                          ->orWhere('customer_id', auth()->user()->id);
                })->delete();
            $response =['res' => true,'msg' => 'Successfully Deleted' ];
        } catch (Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }        
        return $response;
    }

     /**
     * Save For Later
     *
     * @param array $request
     * @return array
     */
    public function saveForLater(Request $request) : array {
        try {
            $user = auth()->user();
            $userId = auth()->user()->id;
            $cart_id = $request->has('cart_id')? $request->cart_id : '';
            $array_cart_id = explode(',',$cart_id);
            
            foreach($array_cart_id as $key=>$cart_id){
                $cartItem = Cart::with('product')->where('id', $cart_id)->where('is_manager_41', '0')->first();  
                // echo "<pre>"; print_r($cartItem); die; 
                if($cartItem->product->is_reward_product == "1"){
                    continue;
                }       
                $cartSaveForLaterData = CartSaveForLater::where(function($query) use ($userId, $cartItem) {
                    $query->where('user_id', $userId)
                        ->where('product_id', $cartItem->product_id);
                })->orWhere('customer_id', $userId)->get();
                
                if ($cartSaveForLaterData->isEmpty()) {
                    $cartItem->group_id = $cartItem->product->group_id;
                    $cartItem->category_id = $cartItem->product->category_id;
                    $cartItem->brand_id = $cartItem->product->brand_id;
                    CartSaveForLater::create($cartItem->toArray());
                }            
                $cartItem->delete();
            }            

            $cartItems = Cart::where('user_id', auth()->user()->id)->orWhere('customer_id',auth()->user()->id)->where('is_manager_41', '0')->get();
           
            $cartSaveForLater = CartSaveForLater::with('product')->where('user_id', auth()->user()->id)->orWhere('customer_id',auth()->user()->id)->get();
            // Transform each cart item
            $cartSaveForLater->transform(function ($cartSaveForLater) {
                $product = $cartSaveForLater->product;

                if (!$product) {
                    return $cartSaveForLater;
                }

                if ($product->photos) {
                    $photoIds = explode(',', $product->photos);
                    $images = Upload::whereIn('id', $photoIds)
                        ->select('id', 'file_name')
                        ->get()
                        ->map(function ($image) {
                            $image->file_name = 'https://mazingbusiness.com/public/' . $image->file_name;
                            return $image;
                        });
                } else {
                    $images = collect();
                }

                $product->setAttribute('images', $images);
                $cartSaveForLater->setRelation('product', $product);

                return $cartSaveForLater;
            });

            $cartSaveForLaterCategory = CartSaveForLater::with('category') // Eager load the related category
            ->where('user_id', auth()->user()->id)
            ->orWhere('customer_id', auth()->user()->id)
            ->selectRaw('category_id, COUNT(*) as product_count') // Select category_id and the product count
            ->groupBy('category_id')
            ->get()
            ->map(function ($item) {
                return [
                    'category_id' => $item->category->id,
                    'category_name' => $item->category->name, // Assuming 'name' is the category's name column
                    'product_count' => $item->product_count,
                ];
            });

            // $overdueAmount = $request->overdueAmount;
            // $dueAmount = $request->dueAmount;
            // $cash_and_carry_item_flag_for_later = CartSaveForLater::where('cash_and_carry_item', '1')->where('user_id', auth()->user()->id)->orWhere('customer_id',auth()->user()->id)->count();

            $response = ['res' => true, 'msg' => 'Successfully save item for letter.', 'cart_item' => $cartItems, 'save-for-later' => $cartSaveForLater, 'save-for-later-category' => $cartSaveForLaterCategory ]; 

        } catch (Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;
    }

    /**
     * Move To Cart
     *
     * @param array $request
     * @return array
     */
    public function moveToCart(Request $request) : array {
        try {
            $user = auth()->user();
            $user_id = auth()->user()->id;        
            $cart_id = $request->has('id')? $request->id : '';

            $array_cart_id = explode(',',$cart_id);
            
            foreach($array_cart_id as $key=>$id){
                $cartItem = CartSaveForLater::where('id', $id)->first();
                $cartItemData = $cartItem->toArray();
                
                unset($cartItemData['group_id']);
                unset($cartItemData['category_id']);
                unset($cartItemData['brand_id']);

                $product = Product::find($cartItemData['product_id']);
                $qty    = (int) $cartItemData['quantity'];
                $userId = (int) $user_id;
                // Unit price for this qty (your helper should return a numeric)
                $price = $this->cartUnitPriceForQuantityAndUser($product, $qty, $userId);
                // Threshold logic
                $target       = (float) env('SPECIAL_DISCOUNT_AMOUNT', 5000);     // e.g. ₹5,000
                $spPercentage = (float) env('SPECIAL_DISCOUNT_PERCENTAGE', 3);    // kept if you use it later
                $subtotal = $price * $qty;
                $product = product_min_qty($product, $userId);

                $cartItemData['price'] = $price;
                
                Cart::create($cartItemData);        
                
                $cartItem->delete();
            }


            $cartItems = Cart::where('user_id', $user_id)->orWhere('customer_id',$user_id)->where('is_manager_41', '0')->get();
           
            $cartSaveForLater = CartSaveForLater::where('user_id', $user_id)->orWhere('customer_id',$user_id)->get();
            $cartSaveForLaterCategory = CartSaveForLater::with('category') // Eager load the related category
            ->where('user_id', $user_id)
            ->orWhere('customer_id', $user_id)
            ->selectRaw('category_id, COUNT(*) as product_count') // Select category_id and the product count
            ->groupBy('category_id')
            ->get()
            ->map(function ($item) {
                return [
                    'category_id' => $item->category->id,
                    'category_name' => $item->category->name, // Assuming 'name' is the category's name column
                    'product_count' => $item->product_count,
                ];
            });

            // $overdueAmount = $request->overdueAmount;
            // $dueAmount = $request->dueAmount;
            // $cash_and_carry_item_flag_for_later = CartSaveForLater::where('cash_and_carry_item', '1')->where('user_id', $user_id)->orWhere('customer_id',$user_id)->count();
            $response = ['res' => true, 'msg' => 'Successfully move to cart.', 'cart_item' => $cartItems, 'save-for-later' => $cartSaveForLater, 'save-for-later-category' => $cartSaveForLaterCategory ];

        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;
    }

    /**
     * Save All No Credit Item for later
     *
     * @param array $request
     * @return array
     */
    public function saveAllNoCreditItemForLater(Request $request) : array {
        try {
            $user = auth()->user();
            $user_id = auth()->user()->id;       
            
            $cartItem = Cart::with('product')->where('cash_and_carry_item', '1')->where('is_manager_41', '0')->where('user_id', $user_id)->orWhere('customer_id',$user_id)->get();

            // echo "<pre>";print_r($cartItem);die();
            if(!$cartItem->isEmpty()){
                foreach($cartItem as $cKey=>$cValue){
                    $cartSaveForLaterData = CartSaveForLater::where(function($query) use ($user_id, $cValue) {
                        $query->where('user_id', $user_id)
                              ->where('product_id', $cValue->product_id);
                    })->orWhere('customer_id', $user_id)->get();
                   
                    if ($cartSaveForLaterData->isEmpty()) {
                        $cValue->group_id = $cValue->product->group_id;
                        $cValue->category_id = $cValue->product->category_id;
                        $cValue->brand_id = $cValue->product->brand_id;
                        CartSaveForLater::create($cValue->toArray());
                    }
                    Cart::where('id',$cValue->id)->delete();
                }
            }

            $cartItems = Cart::where('user_id', $user_id)->where('is_manager_41', '0')->orWhere('customer_id',$user_id)->get();           
            $cartSaveForLater = CartSaveForLater::where('user_id', $user_id)->orWhere('customer_id',$user_id)->get();
            $cartSaveForLaterCategory = CartSaveForLater::with('category') // Eager load the related category
            ->where('user_id', $user_id)
            ->orWhere('customer_id', $user_id)
            ->selectRaw('category_id, COUNT(*) as product_count') // Select category_id and the product count
            ->groupBy('category_id')
            ->get()
            ->map(function ($item) {
                return [
                    'category_id' => $item->category->id,
                    'category_name' => $item->category->name, // Assuming 'name' is the category's name column
                    'product_count' => $item->product_count,
                ];
            });            
            $response = ['res' => true, 'msg' => 'Successfully move to save for leter.', 'cart_item' => $cartItems, 'save-for-later' => $cartSaveForLater, 'save-for-later-category' => $cartSaveForLaterCategory ];

        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;

    }

    /**
     * Move All No Credit Item to cart
     *
     * @param array $request
     * @return array
     */
    public function moveAllNoCreditItemToCart(Request $request) : array {
        try {
            $user = auth()->user();
            $user_id = auth()->user()->id;       
            
            $cartItem = CartSaveForLater::where('cash_and_carry_item', '1')->where('user_id', $user_id)->orWhere('customer_id',$user_id)->get();
            $cartItemData = $cartItem->toArray();
            if(!$cartItem->isEmpty()){
                foreach($cartItem as $cKey=>$cValue){
                    $cartItemData = $cValue->toArray();
                    unset($cartItemData['group_id']);
                    unset($cartItemData['category_id']);
                    unset($cartItemData['brand_id']);
                    
                    Cart::create($cartItemData);
                    
                    CartSaveForLater::where('id',$cValue->id)->delete();
                }
            }

            $cartItems = Cart::where('user_id', $user_id)->orWhere('customer_id',$user_id)->where('is_manager_41', '0')->get();           
            $cartSaveForLater = CartSaveForLater::where('user_id', $user_id)->orWhere('customer_id',$user_id)->get();
            $cartSaveForLaterCategory = CartSaveForLater::with('category') // Eager load the related category
            ->where('user_id', $user_id)
            ->orWhere('customer_id', $user_id)
            ->selectRaw('category_id, COUNT(*) as product_count') // Select category_id and the product count
            ->groupBy('category_id')
            ->get()
            ->map(function ($item) {
                return [
                    'category_id' => $item->category->id,
                    'category_name' => $item->category->name, // Assuming 'name' is the category's name column
                    'product_count' => $item->product_count,
                ];
            });            
            $response = ['res' => true, 'msg' => 'Successfully move to cart.', 'cart_item' => $cartItems, 'save-for-later' => $cartSaveForLater, 'save-for-later-category' => $cartSaveForLaterCategory ];

        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;
    }

    /**
     * View Full Statement
     *
     * @param array $request
     * @return array
     */
    public function viewFullStatement(Request $request):array
    {
        try {
            $user_id = auth()->user()->id;       
            $userData = User::where('id', $user_id)->first();

            $statementArray = array();
            
            $currentDate = date('Y-m-d');
            $currentMonth = date('m');
            $currentYear = date('Y');

            $totalOverdueAmount = 0;
            $totalDueAmount = 0;

            // Define financial year date range based on the current date
            if ($currentMonth >= 4) {
                $from_date = date('Y-04-01'); // Start of financial year
                $to_date = date('Y-03-31', strtotime('+1 year')); // End of financial year
            } else {
                $from_date = date('Y-04-01', strtotime('-1 year')); // Previous year April
                $to_date = date('Y-03-31'); // Current year March
            }

            // Limit the 'to_date' to the current date
            if ($to_date > $currentDate) {
                $to_date = $currentDate;
            }

            $userAddressGSTData = Address::selectRaw('MIN(id) as id, gstin, MIN(acc_code) as acc_code, MIN(company_name) as company_name')
            ->where('acc_code', '!=', '')
            ->where('user_id', $userData->id)
            ->groupBy('gstin')
            ->orderBy('acc_code', 'ASC')
            ->get();
            // echo "<pre>"; print_r($userAddressGSTData); die;
            foreach($userAddressGSTData as $uAkey=>$uAvalue){
                $party_code = $uAvalue->acc_code;

                //-------------------------------- refresh Statement service --------------------------------------
                $this->StatementRefreshService=new StatementRefreshService();
                $response = $this->StatementRefreshService->refreshStatement($party_code, '1', '1');
                // $statement_data = $response['data']['statement_data'];
                // echo "<pre>"; print_r($statement_data); die();
                //--------------------------------------------------------------------------------------------------

                // ----- New Logic Start -----
                $statementData = array();
                $userAddress = Address::where('acc_code', $party_code)->first();
                $userData = User::where('id', $userAddress->user_id)->first();

                if (!$userData) {
                    return response()->json(['error' => 'User or address not found'], 404);
                }                

                // Retrieve the address information
                $company_name = $userAddress->company_name ?? 'Company Name not found';
                $address = $userAddress->address ?? 'Address not found';
                $address_2 = $userAddress->address_2 ?? '';
                $postal_code = $userAddress->postal_code ?? '';

                if ($userAddress) {
                    $gstin = $userAddress->gstin;
                    $userAddressData = Address::where('user_id', $userData->id)->where('gstin', $gstin)->get();
                } else {
                    $userAddressData = collect(); // Return empty collection if no address found
                }
                
                $overdueAmount = 0;
                $dueAmount = 0;
                // echo "<pre>"; print_r($userAddressData);die;
                foreach ($userAddressData as $uValue) {
                    $decodedData = json_decode($uValue->statement_data, true);        
                    if (is_array($decodedData)) {
                        // Remove "closing C/f......" entries
                        $filteredData = array_filter($decodedData, function ($item) {
                            return !isset($item['ledgername']) || stripos($item['ledgername'], 'closing C/f...') === false;
                        });        
                        $statementData[$uValue->id] = $filteredData;
                        $overdueAmount += $uValue->overdue_amount;
                        $dueAmount += $uValue->due_amount;
                    }
                }

                $mergedData = [];
                foreach ($statementData as $data) {
                    $mergedData = array_merge($mergedData, $data);
                }
                usort($mergedData, function ($a, $b) {
                    return strtotime($a['trn_date']) - strtotime($b['trn_date']);
                });
                $statementData = array_values($mergedData);
                $balance = 0;
                
                foreach ($statementData as $gKey=>$gValue) {
                    if($gValue['ledgername'] == 'Opening b/f...'){
                        $balance = $gValue['dramount'] != 0.00 ? $gValue['dramount'] : -$gValue['cramount'];
                    }else{
                        $balance += (float)$gValue['dramount'] - (float)$gValue['cramount'];
                    }
                    
                    // single_price(trim($balance,'-'));
                    $statementData[$gKey]['running_balance'] = $balance;
                    // die;
                }
                
                if(isset($balance)){
                    $tempArray = array();
                    $tempArray['trn_no'] = "";
                    $tempArray['trn_date'] = date('Y-m-d');
                    $tempArray['vouchertypebasename'] = "";
                    $tempArray['ledgername'] = "closing C/f...";
                    // $amount = explode('₹',$value[5]);
                    $tempArray['ledgerid'] = "";
                    if($balance >= 0){
                        $tempArray['cramount'] = (float)str_replace(',', '',$balance);
                        $tempArray['dramount'] = (float)0.00;
                    }else{
                        $tempArray['dramount'] = (float)str_replace(',', '',$balance);
                        $tempArray['cramount'] = (float)0.00;
                    }
                    $tempArray['narration'] = "";
                    $statementData[] = $tempArray;
                }
                
                // ----- New Logic End -----

                // Variables to store balances
                $openingBalance = "0";
                $closingBalance = "0";
                $openDrOrCr = "";
                $closeDrOrCr = "";
                $overdueDrOrCr = 'Dr'; // Default value for overdue Dr/Cr

                // Calculate total debit
                $totalDebit = 0;
                foreach ($statementData as $transaction) {
                    if (isset($transaction['dramount']) && $transaction['dramount'] != "0.00") {
                        $totalDebit += floatval($transaction['dramount']);
                    }
                }

                // Get user credit limit and calculate available credit
                $creditLimit = floatval($userData->credit_limit);
                $availableCredit = $creditLimit - $totalDebit;

                $getOverdueData = $statementData;
                
                // Iterate through statement data and process transactions
                foreach ($statementData as $transaction) {
                    if (isset($transaction['ledgername']) && $transaction['ledgername'] == "Opening b/f...") {
                        $openingBalance = ($transaction['dramount'] != "0.00") ? floatval($transaction['dramount']) : floatval($transaction['cramount']);
                        $openDrOrCr = ($transaction['dramount'] != "0.00") ? "Dr" : "Cr";
                    } elseif (isset($transaction['ledgername']) && $transaction['ledgername'] == "closing C/f...") {
                        $closingBalance = ($transaction['dramount'] != "0.00") ? floatval($transaction['dramount']) : floatval($transaction['cramount']);
                        $closeDrOrCr = ($transaction['dramount'] != "0.00") ? "Dr" : "Cr";

                        // Set dueAmount and overdueAmount and also set overdueDrOrCr based on closing balance
                        if ($transaction['dramount'] != "0.00") {
                            $dueAmount = floatval($transaction['dramount']);
                            $overdueDrOrCr = 'Dr';
                        } else {
                            $dueAmount = floatval($transaction['cramount']);
                            $overdueDrOrCr = 'Cr';
                        }

                        $cloasingDrAmount = $transaction['dramount'];
                        $cloasingCrAmount = $transaction['cramount'];
                        $overdueDateFrom = date('Y-m-d', strtotime('-' . $userData->credit_days . ' days'));

                        if ($cloasingCrAmount > 0) {
                            $drBalanceBeforeOVDate = 0;
                            $crBalanceBeforeOVDate = 0;
                            $getOverdueData = array_reverse($getOverdueData);

                            foreach ($getOverdueData as $ovValue) {
                                if ($ovValue['ledgername'] != 'closing C/f...') {
                                    if (strtotime($ovValue['trn_date']) > strtotime($overdueDateFrom)) {
                                        $crBalanceBeforeOVDate += $ovValue['cramount'];
                                    } else {
                                        $drBalanceBeforeOVDate += $ovValue['dramount'];
                                        $crBalanceBeforeOVDate += $ovValue['cramount'];
                                    }
                                }
                            }
                            $overdueAmount = $drBalanceBeforeOVDate - $crBalanceBeforeOVDate;
                        }

                        if ($overdueAmount <= 0) {
                            $overdueDrOrCr = 'Cr';
                            $overdueAmount = 0;
                        } else {
                            $overdueDrOrCr = 'Dr';
                        }
                    }
                }
                
                // --------- Start Calculate the Ovedue date and balance and update the statement for pdf -------
                $overdueAmount = "0";
                $openingBalance="0";
                $openDrOrCr="";
                $closingBalance="0";
                $closeDrOrCr="";
                $dueAmount="0";
                $overdueDateFrom="";
                $overdueDrOrCr="";
                $overDueMark = array();
                $drBalance = 0;
                $crBalance = 0;
                $drBalanceBeforeOVDate = 0;
                $crBalanceBeforeOVDate = 0;
                $getOverdueData = $statementData;
                $getOverdueData = array_reverse($getOverdueData);
                $overdueDateFrom = date('Y-m-d', strtotime('-' . $userData->credit_days . ' days'));
                foreach($getOverdueData as $ovKey=>$ovValue){
                    if($ovValue['ledgername'] != 'closing C/f...'){
                        if(strtotime($ovValue['trn_date']) > strtotime($overdueDateFrom)){
                            // $drBalanceBeforeOVDate += $ovValue['dramount'];
                            $crBalanceBeforeOVDate += $ovValue['cramount'];
                        }else{
                            $drBalanceBeforeOVDate += $ovValue['dramount'];
                            $crBalanceBeforeOVDate += $ovValue['cramount'];
                        }
                    }
                }

                $totalOverdueAmount += $overdueAmount = $temOverDueBalance = $drBalanceBeforeOVDate - $crBalanceBeforeOVDate;
                $overDueMark = array();
                foreach($getOverdueData as $ovKey=>$ovValue){
                    if($ovValue['ledgername'] != 'closing C/f...'){
                        if(strtotime($ovValue['trn_date']) > strtotime($overdueDateFrom)){
                            // $drBalanceBeforeOVDate += $ovValue['dramount'];
                            // $crBalanceBeforeOVDate += $ovValue['cramount'];
                        }elseif(strtotime($ovValue['trn_date']) <= strtotime($overdueDateFrom) AND $temOverDueBalance > 0 AND $ovValue['dramount'] != '0.00'){
                            $temOverDueBalance -= $ovValue['dramount'];
                            $date1 = $ovValue['trn_date'];
                            $date2 = $overdueDateFrom;        
                            $diff = abs(strtotime($date2) - strtotime($date1));

                            $dateDifference = floor($diff / (60 * 60 * 24)).' days';
                            if($temOverDueBalance >= 0){
                                $overDueMark[] = [
                                    'trn_no' => $ovValue['trn_no'],
                                    'trn_date' => $ovValue['trn_date'],
                                    'overdue_by_day' => $dateDifference,
                                    'overdue_staus' => 'Overdue'
                                ];
                            }else{
                                $overDueMark[] = [
                                    'trn_no' => $ovValue['trn_no'],
                                    'trn_date' => $ovValue['trn_date'],
                                    'overdue_by_day' => $dateDifference,
                                    'overdue_staus' => 'Pertial Overdue'
                                ];
                            }
                        }
                    }
                }

                if($overdueAmount <= 0){
                    $overdueDrOrCr = 'Cr';
                    $overdueAmount = 0;
                }else{
                    $overdueDrOrCr = 'Dr';
                }

                // $getData = $statementData;
                if(count($overDueMark) > 0){
                    $overDueMarkTrnNos = array_column($overDueMark, 'trn_no');
                    $overDueMarkOverdueStaus = array_column($overDueMark, 'overdue_staus');
                    $overDueMarkByDay = array_column($overDueMark, 'overdue_by_day');
                }
                // echo "<pre>"; print_r($overDueMark);die;

                foreach($statementData as $gKey=>$gValue){                
                    if($gValue['ledgername'] == "Opening b/f..."){
                        if($gValue['dramount'] != "0.00"){
                            $openingBalance = $gValue['dramount'];
                            $openDrOrCr = "Dr";
                        }else{
                            $openingBalance = $gValue['cramount'];
                            $openDrOrCr = "Cr";
                        }
                    }else if($gValue['ledgername'] == "closing C/f..."){
                        if($gValue['dramount'] != "0.00"){
                            $closingBalance = $gValue['dramount'];
                            // $dueAmount = $gValue['dramount'];
                            // $closeDrOrCr = "Dr";
                        }else{
                            $closingBalance = $gValue['cramount'];
                            // $closeDrOrCr = "Cr";
                            // $dueAmount = $gValue['cramount'];
                        }
                    }
                    if(count($overDueMark) > 0) {
                        $key = array_search($gValue['trn_no'], $overDueMarkTrnNos);
                        if ($key !== false) {
                            $statementData[$gKey]['overdue_status'] = $overDueMarkOverdueStaus[$key];
                            $statementData[$gKey]['overdue_by_day'] = $overDueMarkByDay[$key];
                            // echo $gValue['trn_date'];
                        }else{
                            if(isset($statementData[$gKey]['overdue_status'])){
                                unset($statementData[$gKey]['overdue_status']);
                                unset($statementData[$gKey]['overdue_by_day']);
                            }
                        }
                    }else{
                        if(isset($statementData[$gKey]['overdue_status'])){
                            unset($statementData[$gKey]['overdue_status']);
                            unset($statementData[$gKey]['overdue_by_day']);
                        }
                    }
                    if ($gValue['dramount'] != 0.00 AND $gValue['ledgername'] != 'closing C/f...') {
                        $drBalance = $drBalance + $gValue['dramount'];
                        $totalDueAmount += $dueAmount = $dueAmount + $gValue['dramount'];
                    } 
                    if($gValue['cramount'] != 0.00 AND $gValue['ledgername'] != 'closing C/f...') {
                        $crBalance = $crBalance + $gValue['cramount'];
                        $totalDueAmount -= $dueAmount = $dueAmount - $gValue['cramount'];
                    }
                    
                }

                $statementArray[$uAkey]['cmp_name'] = $uAvalue->company_name;
                $statementArray[$uAkey]['party_code'] = $uAvalue->acc_code;
                $statementArray[$uAkey]['statement'] = $statementData;
            }

            // echo "<pre>";print_r($statementArray);die;
            // $overdueAmount = ceil($overdueAmount);
            if ($totalOverdueAmount <= 0) {
                $overdueDrOrCr = 'Cr';
                $totalOverdueAmount = 0;
            } else {
                $overdueDrOrCr = 'Dr';
            }
            // $dueAmount = ceil($dueAmount);
            if ($totalDueAmount <= 0) {
                $dueDrOrCr = 'Cr';
                $totalDueAmount = 0;
            } else {
                $dueDrOrCr = 'Dr';
            }
            // --------------------------------- Calculate Due and Overdue amount --------------------------------------

            // Prepare and generate the PDF
            $randomNumber = rand(1000, 9999);
            $fileName = 'statement-' . $randomNumber . '.pdf';
            
            $overdueAmount = $totalOverdueAmount;
            $dueAmount = $totalDueAmount;

            // Load the Blade view for the PDF generation
            $pdf = PDF::loadView('cart::statement_from_cart_pdf', compact(
                'userData',
                'statementArray',
                'from_date',
                'to_date',
                'overdueAmount',
                'overdueDrOrCr',
                'dueDrOrCr',
                'dueAmount'
            ))->save(public_path('statements/' . $fileName));

            return ['pdf_url' =>'https://mazingbusiness.com/mazing_business_react/public/statements/' . $fileName];
        } catch (\Exception $e) {
            // Log any other exceptions
            \Log::error('An error occurred: ' . $e->getMessage());
            return[
                'status' => 'Error',
                'message' => 'An unexpected error occurred.' . $e->getMessage(),
            ];
        }
    }
    
    public function viewFullStatementBackup10_06_2025(Request $request):array
    {
        try {
            $user_id = auth()->user()->id;       
            // --------------------------------- Calculate Due and Overdue amount --------------------------------------
            $currentDate = date('Y-m-d');
            $currentMonth = date('m');
            $currentYear = date('Y');
            $overdueDateFrom="";
            $overdueAmount="0";

            $openingBalance="0";
            $drBalance = 0;
            $crBalance = 0;
            $dueAmount = 0;
            $openDrOrCr = "";
            $closeDrOrCr = "";
            $closingBalance = 0;
            $dueDrOrCr  = "";            

            $userData = User::where('id', $user_id)->first();
            $columns = Schema::getColumnListing('addresses');
            $selectColumns = [];
            foreach ($columns as $column) {
                $selectColumns[] = DB::raw("MIN($column) as $column");
            }
            $selectColumns[] = DB::raw('MIN(id) as min_id'); // Aggregate the `id` column
            $selectColumns[] = 'gstin';

            $userAddressData = Address::select($selectColumns)
                ->where('acc_code', '!=', '')
                ->where('user_id', $userData->id)
                ->groupBy('gstin')
                ->orderBy('min_id', 'ASC') // Order by the aggregated `id`
                ->get();
            $statementArray = array();
            foreach($userAddressData as $key=>$value){
                $party_code = $value->acc_code;
                if ($currentMonth >= 4) {
                    $fy_form_date = date('Y-04-01'); // Start of financial year
                    $fy_to_date = date('Y-03-31', strtotime('+1 year')); // End of financial year (next year)
                } else {
                    $fy_form_date = date('Y-04-01', strtotime('-1 year')); // Previous year April
                    $fy_to_date = date('Y-03-31'); // Current year March
                }
                $from_date = $fy_form_date;
                $to_date = $fy_to_date;
                $headers = [
                    'authtoken' => '65d448afc6f6b',
                ];
                $body = [
                    'party_code' => $party_code,
                    'from_date' => $from_date,
                    'to_date' =>  $to_date,
                ];
                $response = Http::withHeaders($headers)->post('https://saleszing.co.in/itaapi/getclientstatement.php', $body);
                \Log::info('Received response from Salzing API For Sync Statement Overdue Calculation', [
                    'status' => $response->status(),
                    'party_code' =>  $party_code,
                    'body' => $response->body()
                ]);
                if ($response->successful()) {
                    $getData = $response->json();
                    $statementArray[$key]['cmp_name'] = $value->company_name;
                    $statementArray[$key]['party_code'] = $value->acc_code;
                    $statementArray[$key]['statement'] = array();
                    if(!empty($getData) AND isset($getData['data']) AND !empty($getData['data'])){
                        $getData = $getData['data'];
                        
                        $closingBalanceResult = array_filter($getData, function ($entry) {
                            return isset($entry['ledgername']) && $entry['ledgername'] === 'closing C/f...';
                        });
                        $closingEntry = reset($closingBalanceResult);
                        $cloasingDrAmount = $closingEntry['dramount'];
                        $cloasingCrAmount = $closingEntry['cramount'];          
                        $overdueDateFrom = date('Y-m-d', strtotime('-' . $userData->credit_days . ' days'));
                        if($cloasingCrAmount > 0){
                            $drBalanceBeforeOVDate = 0;
                            $crBalanceBeforeOVDate = 0;
                            $getData = array_reverse($getData);
                            foreach($getData as $ovKey=>$gValue){
                                if($gValue['ledgername'] != 'closing C/f...'){
                                    if(strtotime($gValue['trn_date']) > strtotime($overdueDateFrom)){
                                        // $drBalanceBeforeOVDate += $ovValue['dramount'];
                                        $crBalanceBeforeOVDate += $gValue['cramount'];
                                    }else{
                                        $drBalanceBeforeOVDate += $gValue['dramount'];
                                        $crBalanceBeforeOVDate += $gValue['cramount'];
                                    }
                                }
                                if ($gValue['dramount'] != 0.00 AND $gValue['ledgername'] != 'closing C/f...') {
                                    $drBalance = $drBalance + $gValue['dramount'];
                                    $dueAmount = $dueAmount + $gValue['dramount'];
                                } 
                                if($gValue['cramount'] != '0.00' AND $gValue['ledgername'] != 'closing C/f...') {
                                    $crBalance = $crBalance + $gValue['cramount'];
                                    $dueAmount = $dueAmount - $gValue['cramount'];
                                }

                            }
                            $overdueAmount = $temOverDueBalance = $drBalanceBeforeOVDate - $crBalanceBeforeOVDate;
                            $overDueMark = array();
                            
                            foreach($getData as $ovKey=>$ovValue){
                                if($ovValue['ledgername'] != 'closing C/f...'){
                                    if(strtotime($ovValue['trn_date']) > strtotime($overdueDateFrom)){
                                        // $drBalanceBeforeOVDate += $ovValue['dramount'];
                                        // $crBalanceBeforeOVDate += $ovValue['cramount'];
                                    }elseif(strtotime($ovValue['trn_date']) <= strtotime($overdueDateFrom) AND $temOverDueBalance > 0 AND $ovValue['dramount'] != '0.00'){
                                        $temOverDueBalance -= $ovValue['dramount'];
                                        $date1 = $ovValue['trn_date'];
                                        $date2 = $overdueDateFrom;
            
                                        $diff = abs(strtotime($date2) - strtotime($date1));
            
                                        $dateDifference = floor($diff / (60 * 60 * 24)).' days';
                                        if($temOverDueBalance >= 0){
                                            $getData[$ovKey]['overdue_by_day'] = $dateDifference;
                                            $getData[$ovKey]['overdue_status'] = 'Overdue';
                                        }else{
                                            $getData[$ovKey]['overdue_by_day'] = $dateDifference;
                                            $getData[$ovKey]['overdue_status'] = 'Pertial Overdue';
                                        }
                                    }
                                }
                            }
                        }
                        if(count($getData) > 0){
                            $statementArray[$key]['statement'] = array_reverse($getData);
                        }                        
                    }
                }
            }
            // echo "<pre>";print_r($statementArray);die;
            // $overdueAmount = ceil($overdueAmount);
            if ($overdueAmount <= 0) {
                $overdueDrOrCr = 'Cr';
                $overdueAmount = 0;
            } else {
                $overdueDrOrCr = 'Dr';
            }
            // $dueAmount = ceil($dueAmount);
            if ($dueAmount <= 0) {
                $dueDrOrCr = 'Cr';
                $dueAmount = 0;
            } else {
                $dueDrOrCr = 'Dr';
            }
            // --------------------------------- Calculate Due and Overdue amount --------------------------------------

            // Prepare and generate the PDF
            $randomNumber = rand(1000, 9999);
            $fileName = 'statement-' . $randomNumber . '.pdf';

            // Load the Blade view for the PDF generation
            $pdf = PDF::loadView('cart::statement_from_cart_pdf', compact(
                'userData',
                'statementArray',
                'from_date',
                'to_date',
                'overdueAmount',
                'overdueDrOrCr',
                'dueDrOrCr',
                'dueAmount'
            ))->save(public_path('statements/' . $fileName));

            return ['pdf_url' =>'https://mazingbusiness.com/mazing_business_react/public/statements/' . $fileName];
        } catch (\Exception $e) {
            // Log any other exceptions
            \Log::error('An error occurred: ' . $e->getMessage());
            return[
                'status' => 'Error',
                'message' => 'An unexpected error occurred.' . $e->getMessage(),
            ];
        }
    }

    /**
     * Get Shippping Address.
     *
     * @param array $request
     * @return array
     */
    public function shippingAddress(Request $request) : array {
        try {
            $user = auth()->user();
            $user_id = auth()->user()->id;        
            $getshippingAddress = Address::where('user_id', auth()->user()->id)->get();
            $getLastOrder = Order::where('user_id', auth()->user()->id)->orderBy('id','DESC')->first();
            $lastOrderAddressId = $getLastOrder ? $getLastOrder->address_id : "";
            $response = ['res' => true, 'msg' => '', 'shipping_address' => $getshippingAddress, 'lastOrderAddressId' => $lastOrderAddressId];
        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;
    }

    /**
     * Update Shippping Address.
     *
     * @param array $request
     * @return array
     */
    public function updateShippingAddressToCart(Request $request) : array {
        try {
            $user = auth()->user();
            $carts = Cart::where('user_id', auth()->user()->id)->where('is_manager_41', '0')
                ->orWhere('customer_id', auth()->user()->id)
                ->update(['address_id' => $request->address_id]);
            $response = ['res' => true, 'msg' => 'Update successfully.'];
        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;
    }

    /**
     * Order Submit.
     *
     * @param array $request
     * @return array
     */
    // public function orderSubmit(Request $request) : array {
    //     try {
    //         $user = auth()->user();
    //         $userData = User::where('id',$user->id)->first();
    //         $carts = Cart::with('product')->where('is_manager_41', '0')->where('user_id',auth()->user()->id)->orWhere('customer_id',auth()->user()->id)->get();
    //         // $id = auth()->user()->id;
    //         // $carts = Cart::with('product')
    //         // ->where('is_manager_41', 0) // apply to everything
    //         // ->where(function ($q) use ($id) {
    //         //     $q->where('user_id', $id)
    //         //     ->orWhere('customer_id', $id);
    //         // })
    //         // ->get();
    //         // echo "<pre>"; print_r($carts); die;
    //         // echo "Hello";die;
    //         $address = Address::where('id', $carts[0]['address_id'])->first(); 
    //         // echo "<pre>"; print_r($carts[0]['address_id']); die;           
    //         $pincode = Pincode::where('pincode', $address->postal_code)->first();
            
    //         // Calculate Payable amount.
    //         $calculatePayableAmount = $this->calculatePayableAmount('database');
    //         $payableAmount = $calculatePayableAmount['payable_amount'];
    //         $cashAndCarryItemSubtotal = $calculatePayableAmount['cash_and_carry_item_subtotal'];
    //         $overdueAmount = $calculatePayableAmount['over_due_amount'];
    //         $normalItemSubtotal = $calculatePayableAmount['normal_item_subtotal'];

    //         $shippingAddress = [];
    //         $address_id = null;
    //         if($address != null) {
    //             $address_id = $address->id;
    //             $shippingAddress['name']         = $user->name;
    //             $shippingAddress['company_name'] = $user->company_name;
    //             $shippingAddress['gstin']        = $user->gstin;
    //             $shippingAddress['email']        = $user->email;
    //             $shippingAddress['address']      = $address->address;
    //             $shippingAddress['country']      = $address->country->name;
    //             $shippingAddress['state']        = $address->state->name;
    //             //$shippingAddress['city']         = $address->city->name;
    //             $shippingAddress['city']         = $pincode->city;
    //             $shippingAddress['postal_code']  = $address->postal_code;
    //             $shippingAddress['phone']        = $address->phone; 
    //             if ($address->latitude || $address->longitude) {
    //                 $shippingAddress['lat_lang'] = $address->latitude . ',' . $address->longitude;
    //             }
    //         }

    //         $combined_order = new CombinedOrder;
    //         $combined_order->user_id = auth()->user()->id;
    //         $combined_order->shipping_address = json_encode($shippingAddress);
    //         $combined_order->save();

    //         $seller_products = array();
    //         foreach ($carts as $cartItem) {
    //             $product_ids = array();
    //             $product = Product::find($cartItem['product_id']);
    //             if (isset($seller_products[$product->user_id])) {
    //                 $product_ids = $seller_products[$product->user_id];
    //             }
    //             array_push($product_ids, $cartItem);
    //             $seller_products[$product->user_id] = $product_ids;
    //             // $normalItemSubtotal += ($cartItem->price * $cartItem->quantity);
    //         }

    //         $no_credit_item_flag = 0;
    //         $cash_and_carry_item_subtotal = 0;
    //         $rewardsValue = 0;
    //         $totalEarnMCoinCustomer = 0;
    //         $totalEarnMCoinManager = 0;
    //         foreach ($seller_products as $seller_product) {
                
    //             // -------------------------------- Conveince Fee ------------------------------
    //             $conveince_fee = 0;
    //             $conveince_fee_percentage = 0;
    //             // if($normalItemSubtotal <= 10000){
    //             //     $conveince_fee = ($normalItemSubtotal * 10)/100;
    //             //     $conveince_fee_percentage = 10;
    //             // }elseif($normalItemSubtotal >= 10000 AND $normalItemSubtotal <= 20000){
    //             //     $conveince_fee = ($normalItemSubtotal * 7)/100;
    //             //     $conveince_fee_percentage = 7;
    //             // }elseif($normalItemSubtotal >= 20000 AND $normalItemSubtotal <= 30000){
    //             //     $conveince_fee = ($normalItemSubtotal * 5)/100;
    //             //     $conveince_fee_percentage = 5;
    //             // }
    //             if($normalItemSubtotal <= 20000){
    //                 $conveince_fee = ($normalItemSubtotal * 5)/100;
    //                 $conveince_fee_percentage = 5;
    //             }


    //             $order = new Order;
    //             $order->combined_order_id = $combined_order->id;
    //             $order->user_id = auth()->user()->id;
    //             $order->shipping_address = $combined_order->shipping_address;
    //             $code = date('Ymd-His') . rand(10, 99);
    //             $order->additional_info = $request->additional_info;
    //             $order->address_id = $address_id;
                
    //             $order->payment_type = 'cash_on_delivery';
    //             $order->delivery_viewed = '0';
    //             $order->payment_status_viewed = '0';
    //             $order->payment_gateway_status = '0';
    //             $order->payable_amount = $payableAmount;
    //             $order->code = $code;
    //             $order->date = strtotime('now');
    //             $order->payment_gateway_status = '0';
    //             $order->order_from = $request->order_from;
    //             $order->shipping_type = 'carrier';
    //             $order->conveince_fee_percentage = $conveince_fee_percentage;

    //             // print_r($order);die;
    //             $order->save();

    //             $subtotal = 0;
    //             $tax = 0;
    //             $shipping = 0;
    //             $coupon_discount = 0;

    //             //Order Details Storing
    //             foreach ($seller_product as $cartItem) {
    //                 // echo "<pre>"; print_r($cartItem); die;
    //                 $product = Product::find($cartItem['product_id']);
    //                 if (isset($cartItem['price'])) {
    //                     if($cartItem['price'] < 0){
    //                         $rawMrp = (float) preg_replace('/[^\d.]/', '', (string) $product->mrp);
    //                         $product->original_mrp = $rawMrp;
    //                         $appliedDiscount = 20;

    //                         if ($userData && isset($userData->discount) && (float) $userData->discount != 0) {
    //                             $appliedDiscount = (float) $userData->discount;
    //                         }
    //                         $discountPrice = $rawMrp * ((100 - $appliedDiscount) / 100);
    //                         $cartItem['price'] = abs((float) $discountPrice);
    //                     }else{
    //                         $cartItem['price'] = abs((float) $cartItem['price']);
    //                     }                        
    //                 }
                    
    //                 if(session()->has('staff_id') AND (session()->get('staff_id')==180 OR session()->get('staff_id')==169 OR session()->get('staff_id')==25606)){
    //                     $subtotal += $cartItem['price'] * $cartItem['quantity'];
    //                     // $tax +=  $cartItem['price'] * $cartItem['quantity'];
    //                     // $tax +=  cart_product_tax($cartItem, $product, false, auth()->user()->id) * $cartItem['quantity'];
    //                 }else{
    //                     $subtotal += $cartItem['price'] * $cartItem['quantity'];
    //                     // $tax +=  cart_product_tax($cartItem, $product, false, auth()->user()->id) * $cartItem['quantity'];
    //                 }                    
    //                 $coupon_discount += $cartItem['discount'];

    //                 $product_variation = $cartItem['variation'];
    //                 if($product_variation != ""){
    //                     $product_stock = $product->stocks->where('product_id', $cartItem['product_id'])->where('is_manager_41', '0')->first();
                        
    //                     // if ($product->digital != 1 && isset($product_stock->qty) && $cartItem['quantity'] > $product_stock->qty && false) {
    //                     //     flash(translate('The requested quantity is not available for ') . $product->getTranslation('name'))->warning();
    //                     //     $order->delete();
    //                     //     return redirect()->route('cart')->send();
    //                     // } elseif (!$product->digital != 1) {
    //                     //     echo "<pre>"; print_r($product_stock); die;
    //                     //     $product_stock->save();
    //                     // }
    //                     if (isset($product_stock->qty) && $cartItem['quantity'] > $product_stock->qty && false) {
    //                         flash(translate('The requested quantity is not available for ') . $product->getTranslation('name'))->warning();
    //                         $order->delete();
    //                         return redirect()->route('cart')->send();
    //                     } else {
    //                         // $product_stock->qty -= $cartItem['quantity'];
    //                         // $product_stock->save();
    //                     }
    //                 }
                    
    //                 //----- M Coin ---------------
    //                 $c_m_coin = 1;
    //                 $m_m_coin = 1;
    //                 $c_m_coin_value = 0;
    //                 $m_m_coin_value = 0;

    //                 $getDrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'dr')->sum('coins');
    //                 $getCrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'cr')->sum('coins');
    //                 $availableMCoinBalance = $getCrMCoinSum - $getDrMCoinSum;

    //                 if($product->is_reward_product == "0"){
    //                     if($product->current_stock == 1){
    //                         $totalEarnMCoinCustomer +=  ceil($cartItem['price'] * $cartItem['quantity']) * $product->c_instock_m_coin;
    //                         $totalEarnMCoinManager +=  ceil($cartItem['price'] * $cartItem['quantity']) * $product->m_instock_m_coin;

    //                         $c_m_coin = $product->c_instock_m_coin;
    //                         $m_m_coin = $product->m_instock_m_coin;
    //                         $c_m_coin_value = ceil($cartItem['price'] * $cartItem['quantity']) * $product->c_instock_m_coin;
    //                         $m_m_coin_value = ceil($cartItem['price'] * $cartItem['quantity']) * $product->m_instock_m_coin;
    //                     }elseif($product->current_stock == 0){
    //                         $totalEarnMCoinCustomer +=  ceil($cartItem['price'] * $cartItem['quantity']) * $product->c_m_coin;
    //                         $totalEarnMCoinManager +=  ceil($cartItem['price'] * $cartItem['quantity']) * $product->m_m_coin;
                            
    //                         $c_m_coin = $product->c_m_coin;
    //                         $m_m_coin = $product->m_m_coin;
    //                         $c_m_coin_value = ceil($cartItem['price'] * $cartItem['quantity']) * $product->c_m_coin;
    //                         $m_m_coin_value = ceil($cartItem['price'] * $cartItem['quantity']) * $product->m_m_coin;                  
    //                     }
    //                 }elseif($product->is_reward_product == "1" AND $availableMCoinBalance >= $product->redeem_m_coin){                        
    //                     // Rewards Product insert
    //                     $mCoinRecord = new MCoin;
    //                     $mCoinRecord->user_id = auth()->user()->id;
    //                     $mCoinRecord->party_code = auth()->user()->party_code;
    //                     $mCoinRecord->type = 'gift';
    //                     $mCoinRecord->coins = $product->redeem_m_coin;
    //                     $mCoinRecord->dr_or_cr = 'dr';
    //                     $mCoinRecord->save();
    //                 }elseif($product->is_reward_product == "1" AND $availableMCoinBalance < $product->redeem_m_coin){
    //                     continue;
    //                 }

    //                 $order_detail = new OrderDetail;
    //                 $order_detail->order_id = $order->id;
    //                 $order_detail->seller_id = $product->user_id;
    //                 $order_detail->product_id = $product->id;
    //                 $order_detail->variation = $product_variation;
    //                 $order_detail->c_m_coin = $c_m_coin;
    //                 $order_detail->m_m_coin = $m_m_coin;
    //                 $order_detail->c_m_coin_value = $c_m_coin_value;
    //                 $order_detail->m_m_coin_value = $m_m_coin_value;
    //                 if(session()->has('staff_id') AND (session()->get('staff_id')==180 OR session()->get('staff_id')==169 OR session()->get('staff_id')==25606)){
    //                     // $order_detail->tax = cart_product_tax($cartItem, $product, false,auth()->user()->id) * $cartItem['quantity'];
    //                     $order_detail->price = $cartItem['price'] * $cartItem['quantity'];
    //                 }else{
    //                     // $order_detail->tax = cart_product_tax($cartItem, $product, false,auth()->user()->id) * $cartItem['quantity'];
    //                     $order_detail->price = $cartItem['price'] * $cartItem['quantity'];
    //                 }                    
                    
    //                 $order_detail->shipping_type = $cartItem['shipping_type'];
    //                 $order_detail->product_referral_code = $cartItem['product_referral_code'];
    //                 $order_detail->shipping_cost = $cartItem['shipping_cost'];
    //                 $order_detail->cash_and_carry_item = $cartItem['cash_and_carry_item'];
    //                 if($cartItem['cash_and_carry_item'] == 1){
    //                     $no_credit_item_flag = 1;
    //                     $cash_and_carry_item_subtotal += $cartItem['price'] * $cartItem['quantity'];
    //                 }

    //                 $shipping += $order_detail->shipping_cost;
    //                 //End of storing shipping cost

    //                 $order_detail->quantity = $cartItem['quantity'];
    //                 $order_detail->applied_offer_id = $cartItem['applied_offer_id'];
    //                 $order_detail->complementary_item = $cartItem['complementary_item'];
    //                 $order_detail->offer_rewards = $cartItem['offer_rewards'];
    //                 if($rewardsValue == 0 AND $cartItem['offer_rewards'] != ""){
    //                     $rewardsValue = $cartItem['offer_rewards'];
    //                 }
    //                 $order_detail->conveince_fee_percentage = $conveince_fee_percentage;

    //                 $hasProductAPIStock = ProductsApi::where('part_no', $cartItem->product->part_no)
    //                     ->where('closing_stock', '>', 0)
    //                     ->exists();

    //                 // sale_instock_seller_item sale
    //                 if (!in_array((int) $product->brand_id, [187, 224], true) && $hasProductAPIStock) {
    //                     $order_detail->sale_instock_seller_item = "1";
    //                 }

    //                 $productPartNo = trim((string) ($product->part_no ?? ''));
    //                 $order_detail->alias_product = $productPartNo !== '' && Product::whereRaw("TRIM(COALESCE(alias_primary_part_no, '')) = ?", [$productPartNo])->exists()
    //                     ? "1"
    //                     : "0";

    //                 $order_detail->save();

    //                 // Cart::where('id',$cartItem['id'])->delete();

    //                 $product->num_of_sale += $cartItem['quantity'];
    //                 $product->save();

    //                 $order->seller_id = $product->user_id;
    //                 $order->shipping_type = $cartItem['shipping_type'];
                    
    //                 if ($cartItem['shipping_type'] == 'pickup_point') {
    //                     $order->pickup_point_id = $cartItem['pickup_point'];
    //                 }
    //                 if ($cartItem['shipping_type'] == 'carrier') {
    //                     $order->carrier_id = $cartItem['carrier_id'];
    //                 }

    //                 if ($product->added_by == 'seller' && $product->user->seller != null) {
    //                     $seller = $product->user->seller;
    //                     $seller->num_of_sale += $cartItem['quantity'];
    //                     $seller->save();
    //                 }

    //             }

    //             $order->grand_total = round($subtotal  + $shipping);
    //             // $order->c_m_coin = $c_m_coin;
    //             // $order->m_m_coin = $m_m_coin;

    //             $order->c_m_coin_value = $totalEarnMCoinCustomer;
    //             $order->m_m_coin_value = $totalEarnMCoinManager;

    //             $total = $combined_order->grand_total + $order->grand_total;
    //             $order->save();
    //         }
    //         $combined_order->save();

    //         // Rewards Offer submit in rewards table
    //         if($rewardsValue != 0){
    //             $user =  // Fetch the user and associated data
    //             $user = User::with('warehouse')->findOrFail(auth()->user()->id);
        
    //             // Create a new record in the RewardPointsOfUser model
    //             RewardPointsOfUser::create([
    //                 'party_code' => $user->party_code,
    //                 'rewards_from' => 'Offer', // Default value
    //                 'warehouse_id' => $user->warehouse->id ?? null,
    //                 'warehouse_name' => $user->warehouse->name ?? null,
    //                 'rewards' => $rewardsValue,
    //                 'dr_or_cr' => 'dr', // Default value
    //             ]);
    //         }

    //         // $order = Order::findOrFail($order_detail['order_id']);
    //         // $font_family = "'Roboto','sans-serif'";
    //         // $direction = 'ltr';
    //         // $text_align = 'left';
    //         // $not_text_align = 'right';
    //         // $config = [];
    //         // $pdf  = PDF::loadView('backend.invoices.proformainvoice', [
    //         //     'order'          => $order,
    //         //     'font_family'    => $font_family,
    //         //     'direction'      => $direction,
    //         //     'text_align'     => $text_align,
    //         //     'not_text_align' => $not_text_align,
    //         // ], [], $config);

    //         // ------------ M Coin ----------------
    //         $appliedMCoin = AppliedMCoin::where('user_id', auth()->user()->id)->first();

    //         if ($appliedMCoin) {

    //             $mCoinRecord = new MCoin;
    //             $mCoinRecord->user_id = $appliedMCoin->user_id;
    //             $mCoinRecord->party_code = $appliedMCoin->party_code;
    //             $mCoinRecord->type = 'credit_note';
    //             $mCoinRecord->coins = $appliedMCoin->coins;
    //             $mCoinRecord->dr_or_cr = 'dr';
    //             $mCoinRecord->save();

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Insert Service Note To Zoho
    //             |--------------------------------------------------------------------------
    //             */
    //             $serviceNoteRequest = new \Illuminate\Http\Request([
    //                 'user_id'      => auth()->user()->id,
    //                 'address_id'   => $address_id,
    //                 'm_coin_value' => $appliedMCoin->coins,
    //                 'code'         => $code,
    //             ]);

    //             $serviceNoteResponse = $this->insertServiceNoteToZoho($serviceNoteRequest);

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Update MCoin invoice_no with credit note number
    //             |--------------------------------------------------------------------------
    //             */
    //             if (
    //                 !empty($serviceNoteResponse['credit_note_number'])
    //             ) {

    //                 $mCoinRecord->invoice_no = $serviceNoteResponse['credit_note_number'];

    //                 // optional if you want purchase invoice id also
    //                 // $mCoinRecord->purchase_invoice_id = $serviceNoteResponse['purchase_invoice_id'];

    //                 $mCoinRecord->save();
    //             }

    //             /*
    //             |--------------------------------------------------------------------------
    //             | Reduce Payable Amount
    //             |--------------------------------------------------------------------------
    //             */
    //             $payableAmount = $payableAmount - number_format(
    //                 (float) $appliedMCoin->coins / (float) config('app.m_coin_redeem_point'),
    //                 2
    //             );

    //             $appliedMCoin->delete();
    //         }

    //         // Payment section 
    //         // if(auth()->user()->id == '24185'){
    //         //     $payableAmount = 1;
    //         // }
    //         $response = $this->iciciPaymentQrCodeGenerater($payableAmount,$order->code);
    //         $responseData = json_decode($response->getContent(), true);
    //         $qrCodeUrl = $responseData['qrCodeUrl'];
    //         $qrmerchantTranId = $responseData['merchantTranId'];
            
    //         // --------------- When need it will correct and open . this generate payment page url form website -----------------------
    //         // $fileName = "";
    //         // $button_variable_encode_part = "";
    //         // $payment_url = "";
    //         // if($qrCodeUrl != ""){
    //         //     $payment_url=$this->generatePaymentUrl($order->code, "payable_amount");
    //         //     // Extract the part after 'pay-amount/'
    //         //     $fileName = substr($payment_url, strpos($payment_url, "pay-amount/") + strlen("pay-amount/"));
    //         //     $button_variable_encode_part=$fileName;
    //         // }
    //         // echo $payment_url; print_r($responseData); die;
    //         // --------------------------------------------------------------------------------------------------------------------------


    //         // the below tab code need to implement.
    //         $first_order=$combined_order->orders->first();
    //         $user = User::where('id',  $first_order->user_id)->first();
                    
    //         $manager_phone_number = User::where('id', $user->manager_id)->pluck('phone')->first();   
    //         $to =[json_decode($first_order->shipping_address)->phone,"+919709555576",$manager_phone_number,'+919930791952','+919730377752','+91989475372'];
    //         // $to =[""];
    //         $client_address = Address::where('id', $first_order->address_id)->first();
    //         $company_name = $client_address->company_name;//json_decode($first_order->shipping_address)->company_name;
    //         $order_id = $first_order->code;
    //         $date = date('d-m-Y H:i A', $first_order->date);

    //         $conveince_fee = 0;
    //         $total_amount = $first_order->grand_total;
    //         if($first_order->conveince_fee_percentage != null){
    //           $total_amount += $conveince_fee = ($first_order->grand_total * $first_order->conveince_fee_percentage)/100;
    //         }
    //         // echo "Hello"; die;
    //         $file_url=$this->invoice_file_path($first_order->id);

    //         // echo "<pre>"; print_r($file_url); die;
    //         $order_data = Order::with('orderDetails.product')->where('id',$first_order->id)->first();
    //         $order_address = Address::where('id', $order->address_id)->first();
            
            
            

    //         // PDF filename stored inside:
    //         // /mazing_business_react/public/pdfs/
    //         $pdfFileName = 'order-' . $order->code . '.pdf';

    //         // Complete physical server path
    //         $pdfAbsolutePath = public_path(
    //             'pdfs/' . $pdfFileName
    //         );

    //         // Filename visible inside WhatsApp
    //         $whatsAppFileName = 'Order-' . $order->code . '.pdf';

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Verify that the generated PDF exists
    //         |--------------------------------------------------------------------------
    //         */

    //         if (!is_file($pdfAbsolutePath)) {
    //             Log::error('Order PDF not found before WhatsApp upload.', [
    //                 'order_id' => $order->id,
    //                 'order_code' => $order->code,
    //                 'path' => $pdfAbsolutePath,
    //             ]);

    //             throw new \Exception(
    //                 'Order PDF was not found: ' . $pdfAbsolutePath
    //             );
    //         }

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Upload PDF directly to WhatsApp
    //         |--------------------------------------------------------------------------
    //         */

    //         $whatsAppService = new WhatsAppService();

    //         $mediaUpload = $whatsAppService->uploadDocument(
    //             $pdfAbsolutePath,
    //             $whatsAppFileName
    //         );

    //         if (
    //             empty($mediaUpload['success']) ||
    //             empty($mediaUpload['media_id'])
    //         ) {
    //             $uploadError = isset($mediaUpload['message'])
    //                 ? $mediaUpload['message']
    //                 : 'Unknown WhatsApp media upload error.';

    //             Log::error('Unable to upload order PDF to WhatsApp.', [
    //                 'order_id' => $order->id,
    //                 'order_code' => $order->code,
    //                 'error' => $uploadError,
    //                 'response' => isset($mediaUpload['response'])
    //                     ? $mediaUpload['response']
    //                     : null,
    //             ]);

    //             throw new \Exception(
    //                 'WhatsApp PDF upload failed: ' . $uploadError
    //             );
    //         }

    //         $mediaId = $mediaUpload['media_id'];

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Prepare WhatsApp template
    //         |--------------------------------------------------------------------------
    //         */

    //         $templateData = [
    //             'name' => 'utility_order_template',

    //             'language' => 'en_US',

    //             'components' => [
    //                 [
    //                     'type' => 'header',

    //                     'parameters' => [
    //                         [
    //                             'type' => 'document',

    //                             'document' => [
    //                                 // Use uploaded WhatsApp media ID
    //                                 'id' => $mediaId,

    //                                 // Filename displayed to the recipient
    //                                 'filename' => $whatsAppFileName,
    //                             ],
    //                         ],
    //                     ],
    //                 ],

    //                 [
    //                     'type' => 'body',

    //                     'parameters' => [
    //                         [
    //                             'type' => 'text',
    //                             'text' => (string) $company_name,
    //                         ],
    //                         [
    //                             'type' => 'text',
    //                             'text' => (string) $order_id,
    //                         ],
    //                         [
    //                             'type' => 'text',
    //                             'text' => (string) $date,
    //                         ],
    //                         [
    //                             'type' => 'text',
    //                             'text' => number_format(
    //                                 (float) $total_amount,
    //                                 2
    //                             ),
    //                         ],
    //                     ],
    //                 ],
    //             ],
    //         ];

    //         /*
    //         |--------------------------------------------------------------------------
    //         | Send message to every recipient
    //         |--------------------------------------------------------------------------
    //         */

    //         $sendResults = [];

    //         foreach ($to as $personToSend) {
    //             $sendResponse = $whatsAppService->sendTemplateMessage(
    //                 $personToSend,
    //                 $templateData
    //             );

    //             $sendResults[] = [
    //                 'recipient' => $personToSend,
    //                 'success' => !empty($sendResponse['success']),
    //                 'message' => isset($sendResponse['message'])
    //                     ? $sendResponse['message']
    //                     : null,
    //                 'response' => isset($sendResponse['response'])
    //                     ? $sendResponse['response']
    //                     : null,
    //             ];

    //             if (empty($sendResponse['success'])) {
    //                 Log::error('Order WhatsApp message failed.', [
    //                     'order_id' => $order->id,
    //                     'order_code' => $order->code,
    //                     'recipient' => $personToSend,
    //                     'result' => $sendResponse,
    //                 ]);
    //             }
    //         }
            
              
    //         //Whatsapp code end


    //          // if($user->id =='24185'){
    //              $this->transportUpdateWhatsapp(
    //                 $first_order->user_id,
    //                 $first_order->address_id
    //             );
    //          // }
            

    //         $this->sendDueOverdueWhatsappMsg();
            
    //         $carts = Cart::where('user_id',auth()->user()->id)->orWhere('customer_id',auth()->user()->id)->where('is_manager_41', '0')->delete();

    //         $response = ['res' => true, 'merchant_tran_id' => $qrmerchantTranId, 'order_data' => $order_data, 'order_address' => $order_address, 'order_code' => $order->code, 'qr_code_url' => $qrCodeUrl, 'payable_amount' => $payableAmount, 'cash-and-carry-item-subtotal' => $cashAndCarryItemSubtotal, 'overdue_amount' => $overdueAmount, 'normal_item_subtotal' => $normalItemSubtotal, 'bank_name' => env('BANK_NAME'), 'account_name' => env('ACCOUNT_NAME'), 'account_number' => env('ACCOUNT_NUMBER'), 'ifcs_code' => env('IFSC_CODE')];

    //     } catch (\Exception $e) {
    //         $errorCode = $e->getCode();
    //         if ($errorCode == 23000) {
    //             $errorMessage = __("direct link already exists");
    //         } else {
    //             $errorMessage = $e->getMessage();//"something went wrong, please try again";
    //         }
    //         $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
    //     }
    //     return $response;
    // }
    
    public function orderSubmit(Request $request) : array {
        $orderSubmitLock = null;
        $orderSubmitLockAcquired = false;

        try {
            $user = auth()->user();
            $userData = User::where('id',$user->id)->first();

            /*
             * Duplicate-order protection:
             * Two order-submit requests could previously read the same cart before
             * either request deleted it, so both requests inserted a full order.
             * A MySQL advisory lock makes submission atomic for each user. The lock
             * is released in finally, including when an exception/early return occurs.
             */
            $orderSubmitLock = 'order_submit_user_' . $user->id;
            $lockResult = DB::selectOne(
                'SELECT GET_LOCK(?, 0) AS lock_acquired',
                [$orderSubmitLock]
            );
            $orderSubmitLockAcquired = (int) ($lockResult->lock_acquired ?? 0) === 1;

            if (!$orderSubmitLockAcquired) {
                return [
                    'res' => false,
                    'msg' => 'Your order is already being submitted. Please wait.',
                    'data' => 'ORDER_SUBMIT_IN_PROGRESS',
                ];
            }

            // Group the owner conditions so is_manager_41 applies to both branches.
            $carts = Cart::with('product')
                ->where('is_manager_41', '0')
                ->where(function ($query) use ($user) {
                    $query->where('user_id', $user->id)
                        ->orWhere('customer_id', $user->id);
                })
                ->get();

            // A repeated request arriving after the first request cleared the cart
            // must stop here instead of creating another order (or reading $carts[0]).
            if ($carts->isEmpty()) {
                return [
                    'res' => false,
                    'msg' => 'Your cart is empty or this order has already been submitted.',
                    'data' => 'EMPTY_CART',
                ];
            }
            /*
             * Daily qualifying in-stock mCoin multipliers (1x / 2x).
             * Load once per order and normalize part numbers for lookup.
             * Products without a daily assignment keep their existing rate.
             */
            $dailyInstockMCoinAssignments = DailyInstockMCoinAssignment::query()
                ->select('part_no', 'mcoin_multiplier')
                ->get()
                ->mapWithKeys(function ($assignment) {
                    return [
                        strtoupper(trim((string) $assignment->part_no))
                            => (int) $assignment->mcoin_multiplier
                    ];
                });

            // echo "<pre>"; print_r($carts); die;
            // echo "Hello";die;
            $address = Address::where('id', $carts[0]['address_id'])->first(); 
            // echo "<pre>"; print_r($carts[0]['address_id']); die;           
            $pincode = Pincode::where('pincode', $address->postal_code)->first();
            
            // Calculate Payable amount.
            $calculatePayableAmount = $this->calculatePayableAmount('database');
            $payableAmount = $calculatePayableAmount['payable_amount'];
            $cashAndCarryItemSubtotal = $calculatePayableAmount['cash_and_carry_item_subtotal'];
            $overdueAmount = $calculatePayableAmount['over_due_amount'];
            $normalItemSubtotal = $calculatePayableAmount['normal_item_subtotal'];

            $shippingAddress = [];
            $address_id = null;
            if($address != null) {
                $address_id = $address->id;
                $shippingAddress['name']         = $user->name;
                $shippingAddress['company_name'] = $user->company_name;
                $shippingAddress['gstin']        = $user->gstin;
                $shippingAddress['email']        = $user->email;
                $shippingAddress['address']      = $address->address;
                $shippingAddress['country']      = $address->country->name;
                $shippingAddress['state']        = $address->state->name;
                //$shippingAddress['city']         = $address->city->name;
                $shippingAddress['city']         = $pincode->city;
                $shippingAddress['postal_code']  = $address->postal_code;
                $shippingAddress['phone']        = $address->phone; 
                if ($address->latitude || $address->longitude) {
                    $shippingAddress['lat_lang'] = $address->latitude . ',' . $address->longitude;
                }
            }

            $combined_order = new CombinedOrder;
            $combined_order->user_id = auth()->user()->id;
            $combined_order->shipping_address = json_encode($shippingAddress);
            $combined_order->save();

            $seller_products = array();
            foreach ($carts as $cartItem) {
                $product_ids = array();
                $product = Product::find($cartItem['product_id']);
                if (isset($seller_products[$product->user_id])) {
                    $product_ids = $seller_products[$product->user_id];
                }
                array_push($product_ids, $cartItem);
                $seller_products[$product->user_id] = $product_ids;
                // $normalItemSubtotal += ($cartItem->price * $cartItem->quantity);
            }

            $no_credit_item_flag = 0;
            $cash_and_carry_item_subtotal = 0;
            $rewardsValue = 0;
            $totalEarnMCoinCustomer = 0;
            $totalEarnMCoinManager = 0;
            foreach ($seller_products as $seller_product) {
                
                // -------------------------------- Conveince Fee ------------------------------
                $conveince_fee = 0;
                $conveince_fee_percentage = 0;
                // if($normalItemSubtotal <= 10000){
                //     $conveince_fee = ($normalItemSubtotal * 10)/100;
                //     $conveince_fee_percentage = 10;
                // }elseif($normalItemSubtotal >= 10000 AND $normalItemSubtotal <= 20000){
                //     $conveince_fee = ($normalItemSubtotal * 7)/100;
                //     $conveince_fee_percentage = 7;
                // }elseif($normalItemSubtotal >= 20000 AND $normalItemSubtotal <= 30000){
                //     $conveince_fee = ($normalItemSubtotal * 5)/100;
                //     $conveince_fee_percentage = 5;
                // }
                if($normalItemSubtotal <= 20000){
                    $conveince_fee = ($normalItemSubtotal * 5)/100;
                    $conveince_fee_percentage = 5;
                }


                $order = new Order;
                $order->combined_order_id = $combined_order->id;
                $order->user_id = auth()->user()->id;
                $order->shipping_address = $combined_order->shipping_address;
                $code = date('Ymd-His') . rand(10, 99);
                $order->additional_info = $request->additional_info;
                $order->address_id = $address_id;
                
                $order->payment_type = 'cash_on_delivery';
                $order->delivery_viewed = '0';
                $order->payment_status_viewed = '0';
                $order->payment_gateway_status = '0';
                $order->payable_amount = $payableAmount;
                $order->code = $code;
                $order->date = strtotime('now');
                $order->payment_gateway_status = '0';
                $order->order_from = $request->order_from;
                $order->shipping_type = 'carrier';
                $order->conveince_fee_percentage = $conveince_fee_percentage;

                // print_r($order);die;
                $order->save();

                $subtotal = 0;
                $tax = 0;
                $shipping = 0;
                $coupon_discount = 0;

                //Order Details Storing
                foreach ($seller_product as $cartItem) {
                    // echo "<pre>"; print_r($cartItem); die;
                    $product = Product::find($cartItem['product_id']);
                    if (isset($cartItem['price'])) {
                        if($cartItem['price'] < 0){
                            $rawMrp = (float) preg_replace('/[^\d.]/', '', (string) $product->mrp);
                            $product->original_mrp = $rawMrp;
                            $appliedDiscount = 20;

                            if ($userData && isset($userData->discount) && (float) $userData->discount != 0) {
                                $appliedDiscount = (float) $userData->discount;
                            }
                            $discountPrice = $rawMrp * ((100 - $appliedDiscount) / 100);
                            $cartItem['price'] = abs((float) $discountPrice);
                        }else{
                            $cartItem['price'] = abs((float) $cartItem['price']);
                        }                        
                    }
                    
                    if(session()->has('staff_id') AND (session()->get('staff_id')==180 OR session()->get('staff_id')==169 OR session()->get('staff_id')==25606)){
                        $subtotal += $cartItem['price'] * $cartItem['quantity'];
                        // $tax +=  $cartItem['price'] * $cartItem['quantity'];
                        // $tax +=  cart_product_tax($cartItem, $product, false, auth()->user()->id) * $cartItem['quantity'];
                    }else{
                        $subtotal += $cartItem['price'] * $cartItem['quantity'];
                        // $tax +=  cart_product_tax($cartItem, $product, false, auth()->user()->id) * $cartItem['quantity'];
                    }                    
                    $coupon_discount += $cartItem['discount'];

                    $product_variation = $cartItem['variation'];
                    if($product_variation != ""){
                        $product_stock = $product->stocks->where('product_id', $cartItem['product_id'])->where('is_manager_41', '0')->first();
                        
                        // if ($product->digital != 1 && isset($product_stock->qty) && $cartItem['quantity'] > $product_stock->qty && false) {
                        //     flash(translate('The requested quantity is not available for ') . $product->getTranslation('name'))->warning();
                        //     $order->delete();
                        //     return redirect()->route('cart')->send();
                        // } elseif (!$product->digital != 1) {
                        //     echo "<pre>"; print_r($product_stock); die;
                        //     $product_stock->save();
                        // }
                        if (isset($product_stock->qty) && $cartItem['quantity'] > $product_stock->qty && false) {
                            flash(translate('The requested quantity is not available for ') . $product->getTranslation('name'))->warning();
                            $order->delete();
                            return redirect()->route('cart')->send();
                        } else {
                            // $product_stock->qty -= $cartItem['quantity'];
                            // $product_stock->save();
                        }
                    }
                    
                    //----- M Coin ---------------
                    $c_m_coin = 1;
                    $m_m_coin = 1;
                    $c_m_coin_value = 0;
                    $m_m_coin_value = 0;

                    $getDrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'dr')->sum('coins');
                    $getCrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'cr')->sum('coins');
                    $availableMCoinBalance = $getCrMCoinSum - $getDrMCoinSum;

                    /*
                    |--------------------------------------------------------------------------
                    | ABM API Stock - Warehouse Wise + Part Number Wise Total
                    |--------------------------------------------------------------------------
                    */

                    $abmStockUrl = 'https://abm.spurspaces.com/manager41/stocks/available';

                    $m41ApiStockMap = [];
                    $m41ApiStockTotalMap = [];

                    try {

                        $res = Http::timeout(12)
                            ->acceptJson()
                            ->get($abmStockUrl);

                        if ($res->ok()) {

                            $json = $res->json();

                            if (
                                !empty($json['success'])
                                && !empty($json['data'])
                                && is_array($json['data'])
                            ) {

                                foreach ($json['data'] as $row) {

                                    $pno = strtoupper(trim((string) ($row['part_no'] ?? '')));
                                    $wh  = trim((string) ($row['warehouse_name'] ?? ''));
                                    $qty = (float) ($row['closing_stock'] ?? 0);

                                    if ($pno !== '' && $wh !== '') {

                                        // Existing warehouse-wise stock mapping
                                        $m41ApiStockMap[$pno][$wh] = $qty;

                                    }
                                }

                                // Calculate total stock of each part across warehouses.
                                foreach ($m41ApiStockMap as $pno => $warehouses) {
                                    $m41ApiStockTotalMap[$pno] = array_sum($warehouses);
                                }
                            }
                        }

                    } catch (\Throwable $e) {
                        $m41ApiStockMap = [];
                        $m41ApiStockTotalMap = [];
                    }
                    
                    /*
                    |--------------------------------------------------------------------------
                    | Combined Stock Calculation - ProductsApi + ABM API
                    |--------------------------------------------------------------------------
                    */

                    $partNo = strtoupper(trim((string) $product->part_no));

                    // Total ProductsApi closing stock across all warehouses
                    $productApiStock = (float) ProductsApi::whereRaw(
                        'UPPER(TRIM(part_no)) = ?',
                        [$partNo]
                    )->sum('closing_stock');

                    // Total ABM API closing stock across all warehouses
                    $abmApiStock = (float) ($m41ApiStockTotalMap[$partNo] ?? 0);

                    // Final combined available stock
                    $totalProductAPIStock = $productApiStock + $abmApiStock;

                    // Product in-stock eligibility
                    $hasProductAPIStock = $totalProductAPIStock > 0;

                    /*
                    |--------------------------------------------------------------------------
                    | Manager mCoin - Daily Assignment
                    |--------------------------------------------------------------------------
                    | If an in-stock product qualifies, use its daily 1x/2x multiplier.
                    | Otherwise use the existing normal manager mCoin rate.
                    |--------------------------------------------------------------------------
                    */

                    $dailyMultiplier = $dailyInstockMCoinAssignments->get($partNo);

                    $hasDailyAssignment = $hasProductAPIStock && $dailyMultiplier !== null;

                    $instockManagerMultiplier = $hasDailyAssignment ? (float) $dailyMultiplier : (float) $product->m_m_coin;

                    if ($product->is_reward_product == "0") {

                        $itemAmount = ceil($cartItem['price'] * $cartItem['quantity']);
                        if ($hasProductAPIStock) {
                            // Customer mCoin remains unchanged.
                            $c_m_coin = $product->c_instock_m_coin;
                            // Manager gets daily 1x/2x if assigned.
                            // Otherwise the normal manager rate.
                            $m_m_coin = $instockManagerMultiplier;

                            $c_m_coin_value = $itemAmount * $c_m_coin;
                            $m_m_coin_value = $itemAmount * $m_m_coin;

                            $totalEarnMCoinCustomer += $c_m_coin_value;
                            $totalEarnMCoinManager += $m_m_coin_value;
                        } elseif (!$hasProductAPIStock && $product->current_stock == "1"){
                            // Existing out-of-stock logic unchanged.
                            $c_m_coin = $product->c_m_coin;
                            $m_m_coin = $product->m_m_coin;

                            $c_m_coin_value = $itemAmount * $c_m_coin;
                            $m_m_coin_value = $itemAmount * $m_m_coin;

                            $totalEarnMCoinCustomer += $c_m_coin_value;
                            $totalEarnMCoinManager += $m_m_coin_value;
                        }
                    }elseif($product->is_reward_product == "1" AND $availableMCoinBalance >= $product->redeem_m_coin){                        
                        // Rewards Product insert
                        $mCoinRecord = new MCoin;
                        $mCoinRecord->user_id = auth()->user()->id;
                        $mCoinRecord->party_code = auth()->user()->party_code;
                        $mCoinRecord->type = 'gift';
                        $mCoinRecord->coins = $product->redeem_m_coin;
                        $mCoinRecord->dr_or_cr = 'dr';
                        $mCoinRecord->save();
                    }elseif($product->is_reward_product == "1" AND $availableMCoinBalance < $product->redeem_m_coin){
                        continue;
                    }

                    $order_detail = new OrderDetail;
                    $order_detail->order_id = $order->id;
                    $order_detail->seller_id = $product->user_id;
                    $order_detail->product_id = $product->id;
                    $order_detail->variation = $product_variation;
                    $order_detail->c_m_coin = $c_m_coin;
                    $order_detail->m_m_coin = $m_m_coin;
                    $order_detail->c_m_coin_value = $c_m_coin_value;
                    $order_detail->m_m_coin_value = $m_m_coin_value;
                    if(session()->has('staff_id') AND (session()->get('staff_id')==180 OR session()->get('staff_id')==169 OR session()->get('staff_id')==25606)){
                        // $order_detail->tax = cart_product_tax($cartItem, $product, false,auth()->user()->id) * $cartItem['quantity'];
                        $order_detail->price = $cartItem['price'] * $cartItem['quantity'];
                    }else{
                        // $order_detail->tax = cart_product_tax($cartItem, $product, false,auth()->user()->id) * $cartItem['quantity'];
                        $order_detail->price = $cartItem['price'] * $cartItem['quantity'];
                    }                    
                    
                    $order_detail->shipping_type = $cartItem['shipping_type'];
                    $order_detail->product_referral_code = $cartItem['product_referral_code'];
                    $order_detail->shipping_cost = $cartItem['shipping_cost'];
                    $order_detail->cash_and_carry_item = $cartItem['cash_and_carry_item'];
                    if($cartItem['cash_and_carry_item'] == 1){
                        $no_credit_item_flag = 1;
                        $cash_and_carry_item_subtotal += $cartItem['price'] * $cartItem['quantity'];
                    }

                    $shipping += $order_detail->shipping_cost;
                    //End of storing shipping cost

                    $order_detail->quantity = $cartItem['quantity'];
                    $order_detail->applied_offer_id = $cartItem['applied_offer_id'];
                    $order_detail->complementary_item = $cartItem['complementary_item'];
                    $order_detail->offer_rewards = $cartItem['offer_rewards'];
                    if($rewardsValue == 0 AND $cartItem['offer_rewards'] != ""){
                        $rewardsValue = $cartItem['offer_rewards'];
                    }
                    $order_detail->conveince_fee_percentage = $conveince_fee_percentage;

                    $hasInstockMcoinProduct = ManagerOfferProduct::where('product_id', $product->id)
                        ->where('instock_mcoin', '1')
                        ->exists();
                    $hasDisabledInstockMcoinProduct = ManagerOfferProduct::where('product_id', $product->id)
                        ->where('instock_mcoin', '0')
                        ->exists();

                    // The Manager Offer setting (instock_mcoin 0 or 1) does not
                    // change the result: when either setting exists, the order
                    // flag follows whether API stock is available.
                    $hasInstockMcoinSetting = $hasInstockMcoinProduct || $hasDisabledInstockMcoinProduct;
                    $order_detail->sale_instock_seller_item = $hasInstockMcoinSetting && $hasProductAPIStock ? "1" : "0";

                    $productPartNo = trim((string) ($product->part_no ?? ''));
                    $order_detail->alias_product = $productPartNo !== '' && Product::whereRaw("TRIM(COALESCE(alias_primary_part_no, '')) = ?", [$productPartNo])->exists()
                        ? "1"
                        : "0";

                    $order_detail->save();

                    /*
                     * Delete only the cart row that was successfully copied to
                     * order_details. Do not bulk-delete the user's whole cart: an
                     * unprocessed/failed cart item must remain available for retry.
                     */
                    Cart::where('id', $cartItem['id'])
                        ->where(function ($query) use ($user) {
                            $query->where('user_id', $user->id)
                                ->orWhere('customer_id', $user->id);
                        })
                        ->delete();

                    $product->num_of_sale += $cartItem['quantity'];
                    $product->save();

                    $order->seller_id = $product->user_id;
                    $order->shipping_type = $cartItem['shipping_type'];
                    
                    if ($cartItem['shipping_type'] == 'pickup_point') {
                        $order->pickup_point_id = $cartItem['pickup_point'];
                    }
                    if ($cartItem['shipping_type'] == 'carrier') {
                        $order->carrier_id = $cartItem['carrier_id'];
                    }

                    if ($product->added_by == 'seller' && $product->user->seller != null) {
                        $seller = $product->user->seller;
                        $seller->num_of_sale += $cartItem['quantity'];
                        $seller->save();
                    }

                }

                $order->grand_total = round($subtotal  + $shipping);
                // $order->c_m_coin = $c_m_coin;
                // $order->m_m_coin = $m_m_coin;

                $order->c_m_coin_value = $totalEarnMCoinCustomer;
                $order->m_m_coin_value = $totalEarnMCoinManager;

                $total = $combined_order->grand_total + $order->grand_total;
                $order->save();
            }
            $combined_order->save();

            // Rewards Offer submit in rewards table
            if($rewardsValue != 0){
                $user =  // Fetch the user and associated data
                $user = User::with('warehouse')->findOrFail(auth()->user()->id);
        
                // Create a new record in the RewardPointsOfUser model
                RewardPointsOfUser::create([
                    'party_code' => $user->party_code,
                    'rewards_from' => 'Offer', // Default value
                    'warehouse_id' => $user->warehouse->id ?? null,
                    'warehouse_name' => $user->warehouse->name ?? null,
                    'rewards' => $rewardsValue,
                    'dr_or_cr' => 'dr', // Default value
                ]);
            }

            // $order = Order::findOrFail($order_detail['order_id']);
            // $font_family = "'Roboto','sans-serif'";
            // $direction = 'ltr';
            // $text_align = 'left';
            // $not_text_align = 'right';
            // $config = [];
            // $pdf  = PDF::loadView('backend.invoices.proformainvoice', [
            //     'order'          => $order,
            //     'font_family'    => $font_family,
            //     'direction'      => $direction,
            //     'text_align'     => $text_align,
            //     'not_text_align' => $not_text_align,
            // ], [], $config);

            // ------------ M Coin ----------------
            $appliedMCoin = AppliedMCoin::where('user_id', auth()->user()->id)->first();

            if ($appliedMCoin) {

                $mCoinRecord = new MCoin;
                $mCoinRecord->user_id = $appliedMCoin->user_id;
                $mCoinRecord->party_code = $appliedMCoin->party_code;
                $mCoinRecord->type = 'credit_note';
                $mCoinRecord->coins = $appliedMCoin->coins;
                $mCoinRecord->dr_or_cr = 'dr';
                $mCoinRecord->save();

                $m_coin_value = $appliedMCoin->coins;

                $appliedMCoin->delete();

                /*
                |--------------------------------------------------------------------------
                | Insert Service Note To Zoho
                |--------------------------------------------------------------------------
                */
                $serviceNoteRequest = new \Illuminate\Http\Request([
                    'user_id'      => auth()->user()->id,
                    'address_id'   => $address_id,
                    'm_coin_value' => $m_coin_value,
                    'code'         => $code,
                ]);

                $serviceNoteResponse = $this->insertServiceNoteToZoho($serviceNoteRequest);

                /*
                |--------------------------------------------------------------------------
                | Update MCoin invoice_no with credit note number
                |--------------------------------------------------------------------------
                */
                if (
                    !empty($serviceNoteResponse['credit_note_number'])
                ) {

                    $mCoinRecord->invoice_no = $serviceNoteResponse['credit_note_number'];

                    // optional if you want purchase invoice id also
                    // $mCoinRecord->purchase_invoice_id = $serviceNoteResponse['purchase_invoice_id'];

                    $mCoinRecord->save();
                }

                /*
                |--------------------------------------------------------------------------
                | Reduce Payable Amount
                |--------------------------------------------------------------------------
                */
                $payableAmount = $payableAmount - number_format(
                    (float) $m_coin_value / (float) config('app.m_coin_redeem_point'),
                    2
                );
            }

            // Payment section 
            // if(auth()->user()->id == '24185'){
            //     $payableAmount = 1;
            // }
            $response = $this->iciciPaymentQrCodeGenerater($payableAmount,
                $order->code);
            $responseData = $response->getData(true);
            if (!$response->isSuccessful() || empty($responseData['qrCodeUrl'])
            ) {
                \Log::error('ICICI QR generation failed during order submission', [
                    'order_code' => $order->code,
                    'payable_amount' => $payableAmount,
                    'response' => $responseData,
                ]);
            
                // Allow order submission without a QR code.
                $qrCodeUrl = '';
                $qrmerchantTranId = '';
            } else {
                $qrCodeUrl = $responseData['qrCodeUrl'];
                $qrmerchantTranId = $responseData['merchantTranId'] ?? '';
            }
            
            // --------------- When need it will correct and open . this generate payment page url form website -----------------------
            // $fileName = "";
            // $button_variable_encode_part = "";
            // $payment_url = "";
            // if($qrCodeUrl != ""){
            //     $payment_url=$this->generatePaymentUrl($order->code, "payable_amount");
            //     // Extract the part after 'pay-amount/'
            //     $fileName = substr($payment_url, strpos($payment_url, "pay-amount/") + strlen("pay-amount/"));
            //     $button_variable_encode_part=$fileName;
            // }
            // echo $payment_url; print_r($responseData); die;
            // --------------------------------------------------------------------------------------------------------------------------
            // the below tab code need to implement.
            $first_order=$combined_order->orders->first();
            $user = User::where('id',  $first_order->user_id)->first();
                    
            $manager_phone_number = User::where('id', $user->manager_id)->pluck('phone')->first();   
            $to =[json_decode($first_order->shipping_address)->phone,"+919709555576",$manager_phone_number,'+919930791952','+919730377752','+919894753728'];
            // $to =[""];
            $client_address = Address::where('id', $first_order->address_id)->first();
            $company_name = $client_address->company_name;//json_decode($first_order->shipping_address)->company_name;
            $order_id = $first_order->code;
            $date = date('d-m-Y H:i A', $first_order->date);

            $conveince_fee = 0;
            $total_amount = $first_order->grand_total;
            if($first_order->conveince_fee_percentage != null){
              $total_amount += $conveince_fee = ($first_order->grand_total * $first_order->conveince_fee_percentage)/100;
            }
            // echo "Hello"; die;
            $file_url=$this->invoice_file_path($first_order->id);

            // echo "<pre>"; print_r($file_url); die;
            $order_data = Order::with('orderDetails.product')->where('id',$first_order->id)->first();
            $order_address = Address::where('id', $order->address_id)->first();
            
            // PDF filename stored inside:
            // /mazing_business_react/public/pdfs/
            $pdfFileName = 'order-' . $order->code . '.pdf';

            // Complete physical server path
            $pdfAbsolutePath = public_path(
                'pdfs/' . $pdfFileName
            );

            // Filename visible inside WhatsApp
            $whatsAppFileName = 'Order-' . $order->code . '.pdf';

            /*
            |--------------------------------------------------------------------------
            | Verify that the generated PDF exists
            |--------------------------------------------------------------------------
            */

            if (!is_file($pdfAbsolutePath)) {
                Log::error('Order PDF not found before WhatsApp upload.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'path' => $pdfAbsolutePath,
                ]);

                throw new \Exception(
                    'Order PDF was not found: ' . $pdfAbsolutePath
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Upload PDF directly to WhatsApp
            |--------------------------------------------------------------------------
            */

            $whatsAppService = new WhatsAppService();

            $mediaUpload = $whatsAppService->uploadDocument(
                $pdfAbsolutePath,
                $whatsAppFileName
            );

            if (
                empty($mediaUpload['success']) ||
                empty($mediaUpload['media_id'])
            ) {
                $uploadError = isset($mediaUpload['message'])
                    ? $mediaUpload['message']
                    : 'Unknown WhatsApp media upload error.';

                Log::error('Unable to upload order PDF to WhatsApp.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'error' => $uploadError,
                    'response' => isset($mediaUpload['response'])
                        ? $mediaUpload['response']
                        : null,
                ]);

                throw new \Exception(
                    'WhatsApp PDF upload failed: ' . $uploadError
                );
            }

            $mediaId = $mediaUpload['media_id'];

            /*
            |--------------------------------------------------------------------------
            | Prepare WhatsApp template
            |--------------------------------------------------------------------------
            */

            $templateData = [
                'name' => 'utility_order_template',

                'language' => 'en_US',

                'components' => [
                    [
                        'type' => 'header',

                        'parameters' => [
                            [
                                'type' => 'document',

                                'document' => [
                                    // Use uploaded WhatsApp media ID
                                    'id' => $mediaId,

                                    // Filename displayed to the recipient
                                    'filename' => $whatsAppFileName,
                                ],
                            ],
                        ],
                    ],

                    [
                        'type' => 'body',

                        'parameters' => [
                            [
                                'type' => 'text',
                                'text' => (string) $company_name,
                            ],
                            [
                                'type' => 'text',
                                'text' => (string) $order_id,
                            ],
                            [
                                'type' => 'text',
                                'text' => (string) $date,
                            ],
                            [
                                'type' => 'text',
                                'text' => number_format(
                                    (float) $total_amount,
                                    2
                                ),
                            ],
                        ],
                    ],
                ],
            ];

            /*
            |--------------------------------------------------------------------------
            | Send message to every recipient
            |--------------------------------------------------------------------------
            */

            $sendResults = [];

            foreach ($to as $personToSend) {
                $sendResponse = $whatsAppService->sendTemplateMessage(
                    $personToSend,
                    $templateData
                );

                $sendResults[] = [
                    'recipient' => $personToSend,
                    'success' => !empty($sendResponse['success']),
                    'message' => isset($sendResponse['message'])
                        ? $sendResponse['message']
                        : null,
                    'response' => isset($sendResponse['response'])
                        ? $sendResponse['response']
                        : null,
                ];

                Log::info('Order update WhatsApp sent.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'recipient' => $personToSend,
                    'result' => $sendResponse,
                ]);

                if (empty($sendResponse['success'])) {
                    Log::error('Order WhatsApp message failed.', [
                        'order_id' => $order->id,
                        'order_code' => $order->code,
                        'recipient' => $personToSend,
                        'result' => $sendResponse,
                    ]);
                }
            }
            //Whatsapp code end
             // if($user->id =='24185'){
                 $this->transportUpdateWhatsapp(
                    $first_order->user_id,
                    $first_order->address_id
                );
             // }
             
            $this->sendDueOverdueWhatsappMsg();
            
            $response = ['res' => true, 'merchant_tran_id' => $qrmerchantTranId, 'order_data' => $order_data, 'order_address' => $order_address, 'order_code' => $order->code, 'qr_code_url' => $qrCodeUrl, 'payable_amount' => $payableAmount, 'cash-and-carry-item-subtotal' => $cashAndCarryItemSubtotal, 'overdue_amount' => $overdueAmount, 'normal_item_subtotal' => $normalItemSubtotal, 'bank_name' => env('BANK_NAME'), 'account_name' => env('ACCOUNT_NAME'), 'account_number' => env('ACCOUNT_NUMBER'), 'ifcs_code' => env('IFSC_CODE')];

        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        } finally {
            if ($orderSubmitLockAcquired && $orderSubmitLock !== null) {
                DB::selectOne('SELECT RELEASE_LOCK(?) AS lock_released', [$orderSubmitLock]);
            }
        }
        return $response;
    }

    public function orderSubmitV2(Request $request) : array {
        $orderSubmitLock = null;
        $orderSubmitLockAcquired = false;

        try {
            $user = auth()->user();
            $userData = User::where('id',$user->id)->first();

            /*
             * Duplicate-order protection:
             * Two order-submit requests could previously read the same cart before
             * either request deleted it, so both requests inserted a full order.
             * A MySQL advisory lock makes submission atomic for each user. The lock
             * is released in finally, including when an exception/early return occurs.
             */
            $orderSubmitLock = 'order_submit_user_' . $user->id;
            $lockResult = DB::selectOne(
                'SELECT GET_LOCK(?, 0) AS lock_acquired',
                [$orderSubmitLock]
            );
            $orderSubmitLockAcquired = (int) ($lockResult->lock_acquired ?? 0) === 1;

            if (!$orderSubmitLockAcquired) {
                return [
                    'res' => false,
                    'msg' => 'Your order is already being submitted. Please wait.',
                    'data' => 'ORDER_SUBMIT_IN_PROGRESS',
                ];
            }

            // Group the owner conditions so is_manager_41 applies to both branches.
            $carts = Cart::with('product')
                ->where('is_manager_41', '0')
                ->where(function ($query) use ($user) {
                    $query->where('user_id', $user->id)
                        ->orWhere('customer_id', $user->id);
                })
                ->get();

            // A repeated request arriving after the first request cleared the cart
            // must stop here instead of creating another order (or reading $carts[0]).
            if ($carts->isEmpty()) {
                return [
                    'res' => false,
                    'msg' => 'Your cart is empty or this order has already been submitted.',
                    'data' => 'EMPTY_CART',
                ];
            }
            // echo "<pre>"; print_r($carts); die;
            // echo "Hello";die;
            $address = Address::where('id', $carts[0]['address_id'])->first(); 
            // echo "<pre>"; print_r($carts[0]['address_id']); die;           
            $pincode = Pincode::where('pincode', $address->postal_code)->first();
            
            // Calculate Payable amount.
            $calculatePayableAmount = $this->calculatePayableAmount('database');
            $payableAmount = $calculatePayableAmount['payable_amount'];
            $cashAndCarryItemSubtotal = $calculatePayableAmount['cash_and_carry_item_subtotal'];
            $overdueAmount = $calculatePayableAmount['over_due_amount'];
            $normalItemSubtotal = $calculatePayableAmount['normal_item_subtotal'];

            $shippingAddress = [];
            $address_id = null;
            if($address != null) {
                $address_id = $address->id;
                $shippingAddress['name']         = $user->name;
                $shippingAddress['company_name'] = $user->company_name;
                $shippingAddress['gstin']        = $user->gstin;
                $shippingAddress['email']        = $user->email;
                $shippingAddress['address']      = $address->address;
                $shippingAddress['country']      = $address->country->name;
                $shippingAddress['state']        = $address->state->name;
                //$shippingAddress['city']         = $address->city->name;
                $shippingAddress['city']         = $pincode->city;
                $shippingAddress['postal_code']  = $address->postal_code;
                $shippingAddress['phone']        = $address->phone; 
                if ($address->latitude || $address->longitude) {
                    $shippingAddress['lat_lang'] = $address->latitude . ',' . $address->longitude;
                }
            }

            $combined_order = new CombinedOrder;
            $combined_order->user_id = auth()->user()->id;
            $combined_order->shipping_address = json_encode($shippingAddress);
            $combined_order->save();

            $seller_products = array();
            foreach ($carts as $cartItem) {
                $product_ids = array();
                $product = Product::find($cartItem['product_id']);
                if (isset($seller_products[$product->user_id])) {
                    $product_ids = $seller_products[$product->user_id];
                }
                array_push($product_ids, $cartItem);
                $seller_products[$product->user_id] = $product_ids;
                // $normalItemSubtotal += ($cartItem->price * $cartItem->quantity);
            }

            $no_credit_item_flag = 0;
            $cash_and_carry_item_subtotal = 0;
            $rewardsValue = 0;
            $totalEarnMCoinCustomer = 0;
            $totalEarnMCoinManager = 0;
            foreach ($seller_products as $seller_product) {
                
                // -------------------------------- Conveince Fee ------------------------------
                $conveince_fee = 0;
                $conveince_fee_percentage = 0;
                // if($normalItemSubtotal <= 10000){
                //     $conveince_fee = ($normalItemSubtotal * 10)/100;
                //     $conveince_fee_percentage = 10;
                // }elseif($normalItemSubtotal >= 10000 AND $normalItemSubtotal <= 20000){
                //     $conveince_fee = ($normalItemSubtotal * 7)/100;
                //     $conveince_fee_percentage = 7;
                // }elseif($normalItemSubtotal >= 20000 AND $normalItemSubtotal <= 30000){
                //     $conveince_fee = ($normalItemSubtotal * 5)/100;
                //     $conveince_fee_percentage = 5;
                // }
                if($normalItemSubtotal <= 20000){
                    $conveince_fee = ($normalItemSubtotal * 5)/100;
                    $conveince_fee_percentage = 5;
                }


                $order = new Order;
                $order->combined_order_id = $combined_order->id;
                $order->user_id = auth()->user()->id;
                $order->shipping_address = $combined_order->shipping_address;
                $code = date('Ymd-His') . rand(10, 99);
                $order->additional_info = $request->additional_info;
                $order->address_id = $address_id;
                
                $order->payment_type = 'cash_on_delivery';
                $order->delivery_viewed = '0';
                $order->payment_status_viewed = '0';
                $order->payment_gateway_status = '0';
                $order->payable_amount = $payableAmount;
                $order->code = $code;
                $order->date = strtotime('now');
                $order->payment_gateway_status = '0';
                $order->order_from = $request->order_from;
                $order->shipping_type = 'carrier';
                $order->conveince_fee_percentage = $conveince_fee_percentage;

                // print_r($order);die;
                $order->save();

                $subtotal = 0;
                $tax = 0;
                $shipping = 0;
                $coupon_discount = 0;

                //Order Details Storing
                foreach ($seller_product as $cartItem) {
                    // echo "<pre>"; print_r($cartItem); die;
                    $product = Product::find($cartItem['product_id']);
                    if (isset($cartItem['price'])) {
                        if($cartItem['price'] < 0){
                            $rawMrp = (float) preg_replace('/[^\d.]/', '', (string) $product->mrp);
                            $product->original_mrp = $rawMrp;
                            $appliedDiscount = 20;

                            if ($userData && isset($userData->discount) && (float) $userData->discount != 0) {
                                $appliedDiscount = (float) $userData->discount;
                            }
                            $discountPrice = $rawMrp * ((100 - $appliedDiscount) / 100);
                            $cartItem['price'] = abs((float) $discountPrice);
                        }else{
                            $cartItem['price'] = abs((float) $cartItem['price']);
                        }                        
                    }
                    
                    if(session()->has('staff_id') AND (session()->get('staff_id')==180 OR session()->get('staff_id')==169 OR session()->get('staff_id')==25606)){
                        $subtotal += $cartItem['price'] * $cartItem['quantity'];
                        // $tax +=  $cartItem['price'] * $cartItem['quantity'];
                        // $tax +=  cart_product_tax($cartItem, $product, false, auth()->user()->id) * $cartItem['quantity'];
                    }else{
                        $subtotal += $cartItem['price'] * $cartItem['quantity'];
                        // $tax +=  cart_product_tax($cartItem, $product, false, auth()->user()->id) * $cartItem['quantity'];
                    }                    
                    $coupon_discount += $cartItem['discount'];

                    $product_variation = $cartItem['variation'];
                    if($product_variation != ""){
                        $product_stock = $product->stocks->where('product_id', $cartItem['product_id'])->where('is_manager_41', '0')->first();
                        
                        // if ($product->digital != 1 && isset($product_stock->qty) && $cartItem['quantity'] > $product_stock->qty && false) {
                        //     flash(translate('The requested quantity is not available for ') . $product->getTranslation('name'))->warning();
                        //     $order->delete();
                        //     return redirect()->route('cart')->send();
                        // } elseif (!$product->digital != 1) {
                        //     echo "<pre>"; print_r($product_stock); die;
                        //     $product_stock->save();
                        // }
                        if (isset($product_stock->qty) && $cartItem['quantity'] > $product_stock->qty && false) {
                            flash(translate('The requested quantity is not available for ') . $product->getTranslation('name'))->warning();
                            $order->delete();
                            return redirect()->route('cart')->send();
                        } else {
                            // $product_stock->qty -= $cartItem['quantity'];
                            // $product_stock->save();
                        }
                    }
                    
                    //----- M Coin ---------------
                    $c_m_coin = 1;
                    $m_m_coin = 1;
                    $c_m_coin_value = 0;
                    $m_m_coin_value = 0;

                    $getDrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'dr')->sum('coins');
                    $getCrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'cr')->sum('coins');
                    $availableMCoinBalance = $getCrMCoinSum - $getDrMCoinSum;

                    if($product->is_reward_product == "0"){
                        if($product->current_stock == 1){
                            $totalEarnMCoinCustomer +=  ceil($cartItem['price'] * $cartItem['quantity']) * $product->c_instock_m_coin;
                            $totalEarnMCoinManager +=  ceil($cartItem['price'] * $cartItem['quantity']) * $product->m_instock_m_coin;

                            $c_m_coin = $product->c_instock_m_coin;
                            $m_m_coin = $product->m_instock_m_coin;
                            $c_m_coin_value = ceil($cartItem['price'] * $cartItem['quantity']) * $product->c_instock_m_coin;
                            $m_m_coin_value = ceil($cartItem['price'] * $cartItem['quantity']) * $product->m_instock_m_coin;
                        }elseif($product->current_stock == 0){
                            $totalEarnMCoinCustomer +=  ceil($cartItem['price'] * $cartItem['quantity']) * $product->c_m_coin;
                            $totalEarnMCoinManager +=  ceil($cartItem['price'] * $cartItem['quantity']) * $product->m_m_coin;
                            
                            $c_m_coin = $product->c_m_coin;
                            $m_m_coin = $product->m_m_coin;
                            $c_m_coin_value = ceil($cartItem['price'] * $cartItem['quantity']) * $product->c_m_coin;
                            $m_m_coin_value = ceil($cartItem['price'] * $cartItem['quantity']) * $product->m_m_coin;                  
                        }
                    }elseif($product->is_reward_product == "1" AND $availableMCoinBalance >= $product->redeem_m_coin){                        
                        // Rewards Product insert
                        $mCoinRecord = new MCoin;
                        $mCoinRecord->user_id = auth()->user()->id;
                        $mCoinRecord->party_code = auth()->user()->party_code;
                        $mCoinRecord->type = 'gift';
                        $mCoinRecord->coins = $product->redeem_m_coin;
                        $mCoinRecord->dr_or_cr = 'dr';
                        $mCoinRecord->save();
                    }elseif($product->is_reward_product == "1" AND $availableMCoinBalance < $product->redeem_m_coin){
                        continue;
                    }

                    $order_detail = new OrderDetail;
                    $order_detail->order_id = $order->id;
                    $order_detail->seller_id = $product->user_id;
                    $order_detail->product_id = $product->id;
                    $order_detail->variation = $product_variation;
                    $order_detail->c_m_coin = $c_m_coin;
                    $order_detail->m_m_coin = $m_m_coin;
                    $order_detail->c_m_coin_value = $c_m_coin_value;
                    $order_detail->m_m_coin_value = $m_m_coin_value;
                    if(session()->has('staff_id') AND (session()->get('staff_id')==180 OR session()->get('staff_id')==169 OR session()->get('staff_id')==25606)){
                        // $order_detail->tax = cart_product_tax($cartItem, $product, false,auth()->user()->id) * $cartItem['quantity'];
                        $order_detail->price = $cartItem['price'] * $cartItem['quantity'];
                    }else{
                        // $order_detail->tax = cart_product_tax($cartItem, $product, false,auth()->user()->id) * $cartItem['quantity'];
                        $order_detail->price = $cartItem['price'] * $cartItem['quantity'];
                    }                    
                    
                    $order_detail->shipping_type = $cartItem['shipping_type'];
                    $order_detail->product_referral_code = $cartItem['product_referral_code'];
                    $order_detail->shipping_cost = $cartItem['shipping_cost'];
                    $order_detail->cash_and_carry_item = $cartItem['cash_and_carry_item'];
                    if($cartItem['cash_and_carry_item'] == 1){
                        $no_credit_item_flag = 1;
                        $cash_and_carry_item_subtotal += $cartItem['price'] * $cartItem['quantity'];
                    }

                    $shipping += $order_detail->shipping_cost;
                    //End of storing shipping cost

                    $order_detail->quantity = $cartItem['quantity'];
                    $order_detail->applied_offer_id = $cartItem['applied_offer_id'];
                    $order_detail->complementary_item = $cartItem['complementary_item'];
                    $order_detail->offer_rewards = $cartItem['offer_rewards'];
                    if($rewardsValue == 0 AND $cartItem['offer_rewards'] != ""){
                        $rewardsValue = $cartItem['offer_rewards'];
                    }
                    $order_detail->conveince_fee_percentage = $conveince_fee_percentage;

                    $hasProductAPIStock = ProductsApi::where('part_no', $cartItem->product->part_no)
                        ->where('closing_stock', '>', 0)
                        ->exists();

                    // sale_instock_seller_item sale
                    if (!in_array((int) $product->brand_id, [187, 224], true) && $hasProductAPIStock) {
                        $order_detail->sale_instock_seller_item = "1";
                    }

                    $productPartNo = trim((string) ($product->part_no ?? ''));
                    $order_detail->alias_product = $productPartNo !== '' && Product::whereRaw("TRIM(COALESCE(alias_primary_part_no, '')) = ?", [$productPartNo])->exists()
                        ? "1"
                        : "0";

                    $order_detail->save();

                    /*
                     * Delete only the cart row that was successfully copied to
                     * order_details. Do not bulk-delete the user's whole cart: an
                     * unprocessed/failed cart item must remain available for retry.
                     */
                    Cart::where('id', $cartItem['id'])
                        ->where(function ($query) use ($user) {
                            $query->where('user_id', $user->id)
                                ->orWhere('customer_id', $user->id);
                        })
                        ->delete();

                    $product->num_of_sale += $cartItem['quantity'];
                    $product->save();

                    $order->seller_id = $product->user_id;
                    $order->shipping_type = $cartItem['shipping_type'];
                    
                    if ($cartItem['shipping_type'] == 'pickup_point') {
                        $order->pickup_point_id = $cartItem['pickup_point'];
                    }
                    if ($cartItem['shipping_type'] == 'carrier') {
                        $order->carrier_id = $cartItem['carrier_id'];
                    }

                    if ($product->added_by == 'seller' && $product->user->seller != null) {
                        $seller = $product->user->seller;
                        $seller->num_of_sale += $cartItem['quantity'];
                        $seller->save();
                    }

                }

                $order->grand_total = round($subtotal  + $shipping);
                // $order->c_m_coin = $c_m_coin;
                // $order->m_m_coin = $m_m_coin;

                $order->c_m_coin_value = $totalEarnMCoinCustomer;
                $order->m_m_coin_value = $totalEarnMCoinManager;

                $total = $combined_order->grand_total + $order->grand_total;
                $order->save();
            }
            $combined_order->save();

            // Rewards Offer submit in rewards table
            if($rewardsValue != 0){
                $user =  // Fetch the user and associated data
                $user = User::with('warehouse')->findOrFail(auth()->user()->id);
        
                // Create a new record in the RewardPointsOfUser model
                RewardPointsOfUser::create([
                    'party_code' => $user->party_code,
                    'rewards_from' => 'Offer', // Default value
                    'warehouse_id' => $user->warehouse->id ?? null,
                    'warehouse_name' => $user->warehouse->name ?? null,
                    'rewards' => $rewardsValue,
                    'dr_or_cr' => 'dr', // Default value
                ]);
            }

            // $order = Order::findOrFail($order_detail['order_id']);
            // $font_family = "'Roboto','sans-serif'";
            // $direction = 'ltr';
            // $text_align = 'left';
            // $not_text_align = 'right';
            // $config = [];
            // $pdf  = PDF::loadView('backend.invoices.proformainvoice', [
            //     'order'          => $order,
            //     'font_family'    => $font_family,
            //     'direction'      => $direction,
            //     'text_align'     => $text_align,
            //     'not_text_align' => $not_text_align,
            // ], [], $config);

            // ------------ M Coin ----------------
            $appliedMCoin = AppliedMCoin::where('user_id', auth()->user()->id)->first();

            if ($appliedMCoin) {

                $mCoinRecord = new MCoin;
                $mCoinRecord->user_id = $appliedMCoin->user_id;
                $mCoinRecord->party_code = $appliedMCoin->party_code;
                $mCoinRecord->type = 'credit_note';
                $mCoinRecord->coins = $appliedMCoin->coins;
                $mCoinRecord->dr_or_cr = 'dr';
                $mCoinRecord->save();

                $m_coin_value = $appliedMCoin->coins;

                $appliedMCoin->delete();

                /*
                |--------------------------------------------------------------------------
                | Insert Service Note To Zoho
                |--------------------------------------------------------------------------
                */
                $serviceNoteRequest = new \Illuminate\Http\Request([
                    'user_id'      => auth()->user()->id,
                    'address_id'   => $address_id,
                    'm_coin_value' => $m_coin_value,
                    'code'         => $code,
                ]);

                $serviceNoteResponse = $this->insertServiceNoteToZoho($serviceNoteRequest);

                /*
                |--------------------------------------------------------------------------
                | Update MCoin invoice_no with credit note number
                |--------------------------------------------------------------------------
                */
                if (
                    !empty($serviceNoteResponse['credit_note_number'])
                ) {

                    $mCoinRecord->invoice_no = $serviceNoteResponse['credit_note_number'];

                    // optional if you want purchase invoice id also
                    // $mCoinRecord->purchase_invoice_id = $serviceNoteResponse['purchase_invoice_id'];

                    $mCoinRecord->save();
                }

                /*
                |--------------------------------------------------------------------------
                | Reduce Payable Amount
                |--------------------------------------------------------------------------
                */
                $payableAmount = $payableAmount - number_format(
                    (float) $m_coin_value / (float) config('app.m_coin_redeem_point'),
                    2
                );

                
            }

            // Payment section 
            // if(auth()->user()->id == '24185'){
            //     $payableAmount = 1;
            // }
            $response = $this->iciciPaymentQrCodeGenerater($payableAmount,$order->code);
            $responseData = json_decode($response->getContent(), true);
            $qrCodeUrl = $responseData['qrCodeUrl'];
            $qrmerchantTranId = $responseData['merchantTranId'];
            
            // --------------- When need it will correct and open . this generate payment page url form website -----------------------
            // $fileName = "";
            // $button_variable_encode_part = "";
            // $payment_url = "";
            // if($qrCodeUrl != ""){
            //     $payment_url=$this->generatePaymentUrl($order->code, "payable_amount");
            //     // Extract the part after 'pay-amount/'
            //     $fileName = substr($payment_url, strpos($payment_url, "pay-amount/") + strlen("pay-amount/"));
            //     $button_variable_encode_part=$fileName;
            // }
            // echo $payment_url; print_r($responseData); die;
            // --------------------------------------------------------------------------------------------------------------------------


            // the below tab code need to implement.
            $first_order=$combined_order->orders->first();
            $user = User::where('id',  $first_order->user_id)->first();
                    
            $manager_phone_number = User::where('id', $user->manager_id)->pluck('phone')->first();   
            $to =[json_decode($first_order->shipping_address)->phone,"+919709555576",$manager_phone_number,'+919930791952','+919730377752','+91989475372'];
            // $to =[""];
            $client_address = Address::where('id', $first_order->address_id)->first();
            $company_name = $client_address->company_name;//json_decode($first_order->shipping_address)->company_name;
            $order_id = $first_order->code;
            $date = date('d-m-Y H:i A', $first_order->date);

            $conveince_fee = 0;
            $total_amount = $first_order->grand_total;
            if($first_order->conveince_fee_percentage != null){
              $total_amount += $conveince_fee = ($first_order->grand_total * $first_order->conveince_fee_percentage)/100;
            }
            // echo "Hello"; die;
            $file_url=$this->invoice_file_path($first_order->id);

            // echo "<pre>"; print_r($file_url); die;
            $order_data = Order::with('orderDetails.product')->where('id',$first_order->id)->first();
            $order_address = Address::where('id', $order->address_id)->first();
            
            
            

            // PDF filename stored inside:
            // /mazing_business_react/public/pdfs/
            $pdfFileName = 'order-' . $order->code . '.pdf';

            // Complete physical server path
            $pdfAbsolutePath = public_path(
                'pdfs/' . $pdfFileName
            );

            // Filename visible inside WhatsApp
            $whatsAppFileName = 'Order-' . $order->code . '.pdf';

            /*
            |--------------------------------------------------------------------------
            | Verify that the generated PDF exists
            |--------------------------------------------------------------------------
            */

            if (!is_file($pdfAbsolutePath)) {
                Log::error('Order PDF not found before WhatsApp upload.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'path' => $pdfAbsolutePath,
                ]);

                throw new \Exception(
                    'Order PDF was not found: ' . $pdfAbsolutePath
                );
            }

            /*
            |--------------------------------------------------------------------------
            | Upload PDF directly to WhatsApp
            |--------------------------------------------------------------------------
            */

            $whatsAppService = new WhatsAppService();

            $mediaUpload = $whatsAppService->uploadDocument(
                $pdfAbsolutePath,
                $whatsAppFileName
            );

            if (
                empty($mediaUpload['success']) ||
                empty($mediaUpload['media_id'])
            ) {
                $uploadError = isset($mediaUpload['message'])
                    ? $mediaUpload['message']
                    : 'Unknown WhatsApp media upload error.';

                Log::error('Unable to upload order PDF to WhatsApp.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'error' => $uploadError,
                    'response' => isset($mediaUpload['response'])
                        ? $mediaUpload['response']
                        : null,
                ]);

                throw new \Exception(
                    'WhatsApp PDF upload failed: ' . $uploadError
                );
            }

            $mediaId = $mediaUpload['media_id'];

            /*
            |--------------------------------------------------------------------------
            | Prepare WhatsApp template
            |--------------------------------------------------------------------------
            */

            $templateData = [
                'name' => 'utility_order_template',

                'language' => 'en_US',

                'components' => [
                    [
                        'type' => 'header',

                        'parameters' => [
                            [
                                'type' => 'document',

                                'document' => [
                                    // Use uploaded WhatsApp media ID
                                    'id' => $mediaId,

                                    // Filename displayed to the recipient
                                    'filename' => $whatsAppFileName,
                                ],
                            ],
                        ],
                    ],

                    [
                        'type' => 'body',

                        'parameters' => [
                            [
                                'type' => 'text',
                                'text' => (string) $company_name,
                            ],
                            [
                                'type' => 'text',
                                'text' => (string) $order_id,
                            ],
                            [
                                'type' => 'text',
                                'text' => (string) $date,
                            ],
                            [
                                'type' => 'text',
                                'text' => number_format(
                                    (float) $total_amount,
                                    2
                                ),
                            ],
                        ],
                    ],
                ],
            ];

            /*
            |--------------------------------------------------------------------------
            | Send message to every recipient
            |--------------------------------------------------------------------------
            */

            $sendResults = [];

            foreach ($to as $personToSend) {
                $sendResponse = $whatsAppService->sendTemplateMessage(
                    $personToSend,
                    $templateData
                );

                $sendResults[] = [
                    'recipient' => $personToSend,
                    'success' => !empty($sendResponse['success']),
                    'message' => isset($sendResponse['message'])
                        ? $sendResponse['message']
                        : null,
                    'response' => isset($sendResponse['response'])
                        ? $sendResponse['response']
                        : null,
                ];

                Log::info('Order update WhatsApp sent.', [
                    'order_id' => $order->id,
                    'order_code' => $order->code,
                    'recipient' => $personToSend,
                    'result' => $sendResponse,
                ]);

                if (empty($sendResponse['success'])) {
                    Log::error('Order WhatsApp message failed.', [
                        'order_id' => $order->id,
                        'order_code' => $order->code,
                        'recipient' => $personToSend,
                        'result' => $sendResponse,
                    ]);
                }
            }
            
              
            //Whatsapp code end


             // if($user->id =='24185'){
                 $this->transportUpdateWhatsapp(
                    $first_order->user_id,
                    $first_order->address_id
                );
             // }
            

            $this->sendDueOverdueWhatsappMsg();
            
            $response = ['res' => true, 'merchant_tran_id' => $qrmerchantTranId, 'order_data' => $order_data, 'order_address' => $order_address, 'order_code' => $order->code, 'qr_code_url' => $qrCodeUrl, 'payable_amount' => $payableAmount, 'cash-and-carry-item-subtotal' => $cashAndCarryItemSubtotal, 'overdue_amount' => $overdueAmount, 'normal_item_subtotal' => $normalItemSubtotal, 'bank_name' => env('BANK_NAME'), 'account_name' => env('ACCOUNT_NAME'), 'account_number' => env('ACCOUNT_NUMBER'), 'ifcs_code' => env('IFSC_CODE')];

        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        } finally {
            if ($orderSubmitLockAcquired && $orderSubmitLock !== null) {
                DB::selectOne('SELECT RELEASE_LOCK(?) AS lock_released', [$orderSubmitLock]);
            }
        }
        return $response;
    }

    private function encryptTransportUserId($userId): string
    {
        $secret = trim((string) env('TRANSPORT_LINK_SECRET'));

        if ($secret === '') {
            throw new \RuntimeException(
                'TRANSPORT_LINK_SECRET is not configured.'
            );
        }

        $key = hash('sha256', $secret, true);

        $iv = random_bytes(12);
        $tag = '';

        $encrypted = openssl_encrypt(
            (string) $userId,
            'aes-256-gcm',
            $key,
            OPENSSL_RAW_DATA,
            $iv,
            $tag
        );

        if ($encrypted === false) {
            throw new \RuntimeException(
                'Unable to encrypt transport user ID.'
            );
        }

        $payload = $iv . $tag . $encrypted;

        return rtrim(
            strtr(
                base64_encode($payload),
                '+/',
                '-_'
            ),
            '='
        );
    }

    public function transportUpdateWhatsapp($userId, $addressId)
    {
        try {

            /*
            |--------------------------------------------------------------------------
            | Customer
            |--------------------------------------------------------------------------
            */

            $user = User::find($userId);

            if (!$user) {
                Log::warning('Transport update WhatsApp skipped: user not found.', [
                    'user_id' => $userId,
                    'address_id' => $addressId,
                ]);

                return [
                    'res' => false,
                    'msg' => 'User not found.',
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Customer Address
            |--------------------------------------------------------------------------
            */

            $address = Address::find($addressId);

            if (!$address) {
                Log::warning('Transport update WhatsApp skipped: address not found.', [
                    'user_id' => $userId,
                    'address_id' => $addressId,
                ]);

                return [
                    'res' => false,
                    'msg' => 'Address not found.',
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | Company Name
            |--------------------------------------------------------------------------
            |
            | Template body {{1}} mein address table ka company_name jayega.
            |
            */

            $companyName = trim((string) $address->company_name);

            if ($companyName === '') {
                $companyName = trim((string) $user->company_name);
            }

            if ($companyName === '') {
                $companyName = trim((string) $user->name);
            }

            if ($companyName === '') {
                $companyName = 'Customer';
            }

            /*
            |--------------------------------------------------------------------------
            | Customer Phone
            |--------------------------------------------------------------------------
            |
            | First preference:
            | addresses.phone
            |
            | Fallback:
            | users.phone
            |
            | Number database se jaisa stored hai, waisa hi pass hoga.
            |
            */

            $customerPhone = trim((string) $address->phone);

            if ($customerPhone === '') {
                $customerPhone = trim((string) $user->phone);
            }

            /*
            |--------------------------------------------------------------------------
            | Manager Phone
            |--------------------------------------------------------------------------
            |
            | Manager users table se user.manager_id ke basis par milega.
            |
            */

            $manager = null;
            $managerPhone = '';

            if (!empty($user->manager_id)) {
                $manager = User::find($user->manager_id);

                if ($manager) {
                    $managerPhone = trim((string) $manager->phone);
                }
            }

            /*
            |--------------------------------------------------------------------------
            | Recipient List
            |--------------------------------------------------------------------------
            */

            $recipients = [];

            if ($customerPhone !== '') {
                $recipients[] = [
                    'type' => 'customer',
                    'user_id' => $user->id,
                    'phone' => $customerPhone,
                ];
            }

            if ($managerPhone !== '') {
                $recipients[] = [
                    'type' => 'manager',
                    'user_id' => $manager->id,
                    'phone' => $managerPhone,
                ];
            }

                 /*
            |--------------------------------------------------------------------------
            | Testing Recipient
            |--------------------------------------------------------------------------
            */

            // $recipients[] = [
            //     'type' => 'testing',
            //     'user_id' => null,
            //     'phone' => '7044300330',
            // ];

            /*
             * Same number customer aur manager dono mein ho to duplicate remove hoga.
             */

            $recipients = collect($recipients)
                ->unique('phone')
                ->values()
                ->all();

            if (empty($recipients)) {
                Log::warning(
                    'Transport update WhatsApp skipped: no customer or manager phone found.',
                    [
                        'user_id' => $userId,
                        'address_id' => $addressId,
                    ]
                );

                return [
                    'res' => false,
                    'msg' => 'Customer and manager phone numbers are not available.',
                ];
            }

            /*
            |--------------------------------------------------------------------------
            | WhatsApp Template
            |--------------------------------------------------------------------------
            |
            | Body {{1}}:
            | addresses.company_name
            |
            | URL button variable:
            | customer user ID
            |
            */
            //$encryptedUserId = Crypt::encryptString((string) $userId);
            $encryptedUserId = $this->encryptTransportUserId($userId);

            $templateData = [
                'name' => 'utility_transport_update',
                'language' => 'en_US',

                'components' => [
                    [
                        'type' => 'body',
                        'parameters' => [
                            [
                                'type' => 'text',
                                'text' => $companyName,
                            ],
                        ],
                    ],

                    [
                        'type' => 'button',
                        'sub_type' => 'url',
                        'index' => '0',

                        'parameters' => [
                            [
                                'type' => 'text',
                                'text' => (string) $encryptedUserId,
                            ],
                        ],
                    ],
                ],
            ];

            /*
            |--------------------------------------------------------------------------
            | Send To Customer And Manager
            |--------------------------------------------------------------------------
            */

            $whatsAppService = new WhatsAppService();

            $sendResults = [];

            foreach ($recipients as $recipient) {

                try {

                    $sendResponse = $whatsAppService->sendTemplateMessage(
                        $recipient['phone'],
                        $templateData
                    );

                    $sendResults[] = [
                        'recipient_type' => $recipient['type'],
                        'recipient_user_id' => $recipient['user_id'],
                        'phone' => $recipient['phone'],
                        'success' => !empty($sendResponse['success']),
                        'response' => $sendResponse,
                    ];

                    Log::info('Transport update WhatsApp sent.', [
                        'customer_user_id' => $userId,
                        'address_id' => $addressId,
                        'recipient_type' => $recipient['type'],
                        'recipient_user_id' => $recipient['user_id'],
                        'phone' => $recipient['phone'],
                        'company_name' => $companyName,
                        'button_variable' => (string) $userId,
                        'response' => $sendResponse,
                    ]);

                } catch (\Throwable $sendException) {

                    $sendResults[] = [
                        'recipient_type' => $recipient['type'],
                        'recipient_user_id' => $recipient['user_id'],
                        'phone' => $recipient['phone'],
                        'success' => false,
                        'error' => $sendException->getMessage(),
                    ];

                    Log::error('Transport update WhatsApp recipient failed.', [
                        'customer_user_id' => $userId,
                        'address_id' => $addressId,
                        'recipient_type' => $recipient['type'],
                        'recipient_user_id' => $recipient['user_id'],
                        'phone' => $recipient['phone'],
                        'error' => $sendException->getMessage(),
                    ]);
                }
            }

            $successCount = collect($sendResults)
                ->where('success', true)
                ->count();

            return [
                'res' => $successCount > 0,
                'msg' => $successCount > 0
                    ? 'Transport update WhatsApp sent successfully.'
                    : 'Transport update WhatsApp could not be sent.',
                'results' => $sendResults,
            ];

        } catch (\Throwable $e) {

            Log::error('Transport update WhatsApp failed.', [
                'user_id' => $userId,
                'address_id' => $addressId,
                'error' => $e->getMessage(),
            ]);

            return [
                'res' => false,
                'msg' => $e->getMessage(),
            ];
        }
    }

    public function sendDueOverdueWhatsappMsg()
    {
        $user = auth()->user();

        // Step 1: Get Order Address Info
        $orderWithAddress = Order::select('orders.id', 'addresses.acc_code', 'addresses.company_name')
            ->join('addresses', 'orders.address_id', '=', 'addresses.id')
            ->where('orders.user_id', $user->id)
            ->first();

        if (!$orderWithAddress) {
            return; // Exit if no address found
        }

        $party_code = $orderWithAddress->acc_code;
        $company_name = $orderWithAddress->company_name ?? 'Customer';
        $managerPhone = $this->getManagerPhone($user->manager_id);

        // Step 2: Calculate due and overdue from addresses table
        $dueData = DB::table('addresses')
            ->where('user_id', $user->id)
            ->selectRaw('
                SUM(CAST(NULLIF(due_amount, "") AS DECIMAL(10,2))) as total_due,
                SUM(CAST(NULLIF(overdue_amount, "") AS DECIMAL(10,2))) as total_overdue
            ')
            ->first();

        $dueAmount = $dueData->total_due ?? 0;
        $overdueAmount = $dueData->total_overdue ?? 0;

        // Step 3: Generate PDF if needed
        // $adminStatementController = new AdminStatementController();
        // $pdf_url = $adminStatementController->generateStatementPdf($party_code, $dueAmount, $overdueAmount, $user);

        $statementPdfRequest = new Request();
        $statementPdfData = app(UserService::class)->statementDownload($statementPdfRequest);
        $pdf_url = $statementPdfData['pdf_url'] ?? '';

        if ($pdf_url == '') {
            return ['res' => false, 'msg' => 'Unable to generate statement PDF.'];
        }

        $pdfUrl = $pdf_url ?? '';
        $statement_button = basename(parse_url($pdfUrl, PHP_URL_PATH) ?: $pdfUrl);

        // Step 4: Only send if due or overdue exists
        if ($dueAmount > 0 || $overdueAmount > 0) {
            // Prepare the message
            if ($dueAmount > 0 && $overdueAmount > 0) {
                $messageLine = "You have a due of *₹" . number_format($dueAmount, 2) . "* and an overdue of *₹" . number_format($overdueAmount, 2) . "*.";
            } elseif ($dueAmount > 0) {
                $messageLine = "You have a due amount of *₹" . number_format($dueAmount, 2) . "*.";
            } else {
                $messageLine = "You have an overdue amount of *₹" . number_format($overdueAmount, 2) . "*.";
            }

            // WhatsApp Template
            $reminder_template_data = [
                'name' => 'utility_due_overdue_template',
                'language' => 'en_US',
                'components' => [
                    [
                        'type' => 'body',
                        'parameters' => [
                            ['type' => 'text', 'text' => $company_name],
                            ['type' => 'text', 'text' => $messageLine],
                        ],
                    ],
                    [
                        'type' => 'button',
                        'sub_type' => 'url',
                        'index' => '0',
                        'parameters' => [
                            ['type' => 'text', 'text' => $statement_button],
                        ],
                    ],
                ],
            ];

            // Step 5: Send WhatsApp to customer and manager
            $customer_phone = $user->phone ?? null;
            $this->WhatsAppService = new WhatsAppService();
            if ($customer_phone) {
                $this->WhatsAppService->sendTemplateMessage($customer_phone, $reminder_template_data);
            }

            if ($managerPhone && $managerPhone !== 'No Manager Phone') {
                $this->WhatsAppService->sendTemplateMessage($managerPhone, $reminder_template_data);
            }

            return ['res' => true, 'msg' => 'WhatsApp message sent successfully.'];
        }

        return ['res' => false, 'msg' => 'No due or overdue amount found.'];
    }

    private function getManagerPhone($managerId)
    {
        $managerData = User::where('id', $managerId)
            ->select('phone')
            ->first();

        return $managerData->phone ?? 'No Manager Phone';  // Default in case manager phone is not found
    }

    public function insertServiceNoteToZoho(Request $request)
    {
        try {
            $user_id = $request->user_id;
            $address_id = $request->address_id;
            $code = $request->code;

            $m_coin_value = (int) ceil(
                $request->m_coin_value / config('app.m_coin_redeem_point')
            );

            $userData = User::findOrFail($user_id);

            $warehouseId = $userData->warehouse_id;
            $addressId = $address_id;

            $note = "Redeem MCoin";
            $sacCode = "996511";
            $rate = $m_coin_value;
            $quantity = 1;

            $address = Address::with('state')->findOrFail($addressId);
            $customerState = strtoupper($address->state->name ?? '');

            $warehouse = Warehouse::findOrFail($warehouseId);

            $companyState = strtoupper(
                User::where('id', $warehouse->user_id)->value('state')
            );

            $warehouseCode = strtoupper(substr($warehouse->name, 0, 3));

            $lastCreditNote = PurchaseInvoice::where(
                    'credit_note_number',
                    'LIKE',
                    $warehouseCode . '/CN/%'
                )
                ->orderBy('id', 'desc')
                ->value('credit_note_number');

            if ($lastCreditNote) {
                $lastNumber = intval(substr($lastCreditNote, -3));
                $newNumber = str_pad($lastNumber + 1, 3, '0', STR_PAD_LEFT);
            } else {
                $newNumber = '001';
            }

            $creditNoteNumber = $warehouseCode . '/CN/' . $newNumber;

            $lastPurchase = PurchaseInvoice::orderBy('id', 'desc')->first();

            $newPurchaseNumber = $lastPurchase
                ? intval(substr($lastPurchase->purchase_no, 3)) + 1
                : 1;

            $purchaseNo = 'pn-' . str_pad($newPurchaseNumber, 3, '0', STR_PAD_LEFT);

            $purchaseInvoiceId = PurchaseInvoice::insertGetId([
                'purchase_no' => $purchaseNo,
                'purchase_order_no' => 'Service Entry',
                'addresses_id' => $addressId,
                'warehouse_id' => $warehouseId,
                'purchase_invoice_type' => 'customer',
                'credit_note_number' => $creditNoteNumber,
                'seller_invoice_no' => $code,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            if (!$purchaseInvoiceId) {
                return [
                    'purchase_invoice_id' => null,
                    'credit_note_number' => null,
                    'error' => 'Failed to create Purchase Invoice',
                ];
            }

            $gstRate = 18;

            $priceExcludingGST = round(
                $rate / (1 + ($gstRate / 100)),
                2
            );

            $grossAmount = round($priceExcludingGST * $quantity, 2);

            $cgst = 0;
            $sgst = 0;
            $igst = 0;

            if ($customerState === $companyState) {
                $cgst = round($grossAmount * 0.09, 2);
                $sgst = round($grossAmount * 0.09, 2);
            } else {
                $igst = round($grossAmount * 0.18, 2);
            }

            PurchaseInvoiceDetail::create([
                'purchase_invoice_id' => $purchaseInvoiceId,
                'purchase_invoice_no' => $purchaseNo,
                'purchase_order_no' => 'Service Entry',
                'part_no' => $note,
                'hsncode' => $sacCode,
                'qty' => $quantity,
                'price' => $priceExcludingGST,
                'gross_amt' => $grossAmount,
                'cgst' => $cgst,
                'sgst' => $sgst,
                'igst' => $igst,
                'tax' => 18,
                'created_at' => now(),
                'updated_at' => now(),
            ]);

            PurchaseInvoice::where('id', $purchaseInvoiceId)->update([
                'total_cgst' => $cgst,
                'total_sgst' => $sgst,
                'total_igst' => $igst,
            ]);

            try {
                $userService = app(UserService::class);
                $userService->createZohoServiceCreditNote($purchaseInvoiceId);
            } catch (\Exception $e) {
                \Log::error('Zoho service credit note error: ' . $e->getMessage());
            }

            return [
                'purchase_invoice_id' => $purchaseInvoiceId,
                'credit_note_number' => $creditNoteNumber,
            ];

        } catch (\Exception $e) {
            \Log::error('insertServiceNoteToZoho Error: ' . $e->getMessage(), [
                'trace' => $e->getTraceAsString(),
            ]);

            return [
                'purchase_invoice_id' => null,
                'credit_note_number' => null,
                'error' => $e->getMessage(),
            ];
        }
    }


    /**
     * Check Payment Status.
     *
     * @param array $request
     * @return array
     */
    public function checkPaymentStatus(Request $request) : array {
        try {
            $user = auth()->user();
            $getWebhookLogStatus = WebhookLog::where('merchantTranId',$request->merchant_tran_id)->first();
            if($getWebhookLogStatus!==NULL){
                $getPayloadData = json_decode($getWebhookLogStatus->payload,true);
                if($getPayloadData['TxnStatus'] == "FAILURE"){
                    $transaction_id=$getPayloadData['merchantTranId'];

                    $paymentHistory = PaymentHistory::where('merchantTranId', $transaction_id)->first();
                    $payment_for =  $paymentHistory->payment_for;
                    $acc_code=$paymentHistory->party_code;

                    $paymentHistory->status = 'FAILURE';
                    $paymentHistory->save();


                    $address = Address::where('acc_code', $acc_code)->first();
                    $customer_name = $address->company_name;
                    $due_amount = $address->due_amount;
                    $overdue_amount = $address->overdue_amount;

                    $user_id = $address->user_id;
                    // Step 1: Search the users table to get the manager_id
                    $user = User::where('id', $user_id)->first();
                    $manager = User::where('id', $user->manager_id)->first();
                    $manager_phone = $manager->phone;

                    $payment_amt=$getPayloadData['PayerAmount'];
                    // $customer_name=$getPayloadData['PayerName'];
                    
                    $payment_url=$this->generatePaymentUrl($acc_code, $payment_for);
                    $pdf_url=$this->generateStatementPdf($acc_code, $due_amount, $overdue_amount, $user);

                    // Extract the part after 'pay-amount/'
                    $fileName = substr($payment_url, strpos($payment_url, "pay-amount/") + strlen("pay-amount/"));
                    $button_variable_encode_part=$fileName;
                    $fileName1 = basename($pdf_url);
                    $button_variable_pdf_filename=$fileName1;

                    $templateData = [
                        'name' => 'utility_failed_payment', // Don't change this template name
                        'language' => 'en_US', 
                        'components' => [
                            
                            [
                                'type' => 'body',
                                'parameters' => [
                                    ['type' => 'text', 'text' => $customer_name],
                                    ['type' => 'text', 'text' => $payment_amt],
                                    ['type' => 'text', 'text' => $manager_phone],
                                    ['type' => 'text', 'text' => $transaction_id],
                                    
                                ],
                            ],

                            [
                                'type' => 'button',
                                'sub_type' => 'url',
                                'index' => '0',
                                'parameters' => [
                                    [
                                        "type" => "text",
                                        "text" => $button_variable_encode_part // Replace $button_text with the actual Parameter for the button.
                                    ],
                                ],
                            ],
                            [
                                'type' => 'button',
                                'sub_type' => 'url',
                                'index' => '1',
                                'parameters' => [
                                    [
                                        "type" => "text",
                                        "text" => $button_variable_pdf_filename // Replace $button_text with the actual Parameter for the button.
                                    ],
                                ],
                            ],
                        ],
                    ];

                    // Convert template data to JSON for logging
                    $jsonTemplateData = json_encode($templateData, JSON_PRETTY_PRINT);

                    // Step 8: Send the WhatsApp message
                    $this->whatsAppService = new WhatsAppService();
                    $jsonResponse = $this->whatsAppService->sendTemplateMessage($user->phone, $templateData);

                    // Log the JSON request for debugging purposes
                    \Log::info('WhatsApp message sent:', ['request' => $jsonResponse]);

                    $response = ['res' => false, 'status' => 'FAILURE'];
                }else{
                    $transaction_id=$getPayloadData['merchantTranId'];

                    $paymentHistory = PaymentHistory::where('merchantTranId', $transaction_id)->first();
                    $acc_code=$paymentHistory->party_code;
                    
                    $address = Address::where('acc_code', $acc_code)->first();
                    $customer_name = $address->company_name;
                    $due_amount = $address->due_amount;
                    $overdue_amount = $address->overdue_amount;

                    $user_id = $address->user_id;
                    // Step 1: Search the users table to get the manager_id
                    $user = User::where('id', $user_id)->first();
                    $manager = User::where('id', $user->manager_id)->first();
                    $manager_phone = $manager->phone;
                    $pdf_url=$this->generateStatementPdf($acc_code, $due_amount, $overdue_amount, $user);
                    
                    $payment_amt=$getPayloadData['PayerAmount'];
                    
                    $fileName1 = basename($pdf_url);
                    $button_variable_pdf_filename=$fileName1;
                    $templateData = [
                        'name' => 'utility_success_payment', // Don't change this template name
                        'language' => 'en_US', 
                        'components' => [                            
                            [
                                'type' => 'body',
                                'parameters' => [
                                    ['type' => 'text', 'text' => $customer_name],
                                    ['type' => 'text', 'text' => $payment_amt],
                                    ['type' => 'text', 'text' => $transaction_id],
                                    ['type' => 'text', 'text' => $manager_phone],
                                ],
                            ],
                            [
                                'type' => 'button',
                                'sub_type' => 'url',
                                'index' => '1',
                                'parameters' => [
                                    [
                                        "type" => "text",
                                        "text" => $button_variable_pdf_filename // Replace $button_text with the actual Parameter for the button.
                                    ],
                                ],
                            ],
                        ],
                    ];
                    
                    // Convert template data to JSON for logging
                    $jsonTemplateData = json_encode($templateData, JSON_PRETTY_PRINT);
                    
                    // Send what app msg Using Laravel Service Container
                    $this->whatsAppService = new WhatsAppService();
                    $jsonResponse = $this->whatsAppService->sendTemplateMessage($user->phone, $templateData);
                    \Log::info('WhatsApp message sent:', ['request' => $jsonResponse]);
                    // if(auth()->user()->id == 24185){
                        // Update payment Status and send the value into Salzing
                        $getOrder = Order::where('code',$paymentHistory->bill_number)->first();
                        $getOrder->payment_gateway_status = 1;
                        $getOrder->save();
                        
                        $paymentHistory->status = 'SUCCESS';
                        $paymentHistory->save();
                        
                        // Push order data to Salezing with (Using Dependency Injection)
                        $request = new Request(['code' => $getOrder->code]);
                        $this->saleszingService->orderPushToSaleszing($request);

                    // }                    
                    $response = ['res' => true, 'status' => 'SUCCESS'];
                }      
            }else{
                $response = ['res' => false, 'status' => 'PENDING'];
            }
        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;
    }

    /**
     * Upi Id Verify And Pay.
     *
     * @param array $request
     * @return array
     */
    public function upiIdVerifyAndPay(Request $request) : array {
        try{
            $user = auth()->user();
            $upi_id = $request->upi_id;
            $order_code = $request->order_code;
            $getOrderData = Order::where('code',$order_code)->first();
            // return response()->json(['status' => 'Error', 'message' => 'Didn\'t get any order.']);
            if($getOrderData !== NULL){
                //Payment amount calculation start
                $payment_amount = 0;
                $userAddressData = Address::where('user_id', auth()->user()->id)
                    ->select('due_amount', 'overdue_amount')
                    ->get();
                $totalDueAmount = 0;
                $totalOverdueAmount = 0;
                foreach ($userAddressData as $address) {
                    // Add due and overdue amounts to totals
                    $totalDueAmount += $address->due_amount;
                    $totalOverdueAmount += $address->overdue_amount;
                }
                $payment_amount = $totalOverdueAmount + $getOrderData->grand_total;
                //Due Overdue calculation start
                $response = $this->paymentWithVirtualAddress($payment_amount,$order_code,$upi_id);
                // echo "<pre>"; print_r($response); die;
                $responseData = json_decode($response->getContent(), true);
                if($responseData['merchantTranId'] == 0){
                    $response =['res' => false, 'merchantTranId' => $responseData['merchantTranId'], 'message' => $responseData['message']];
                }else{
                    $response =['res' => true, 'merchantTranId' => $responseData['merchantTranId'], 'message' => $responseData['message']];
                }                
            }else{
                $response =['res' => false, 'merchantTranId' => '0', 'message' => 'Didn\'t get any order.'];
            }
        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;        
    }

    /**
     * Apply Offer.
     *
     * @param array $request
     * @return array
     */
    public function applyOffer($request){
        try{
            $user = auth()->user();
            $offer_id = $request->offer_id;
            $currentDate = now();
            $userDiscount = $this->normalizePrice($user->discount ?? 0);
            $discount = ($userDiscount > 0 && $userDiscount <= 100)
                ? $userDiscount
                : 20;
            $offers = Offer::with('offerProducts','offerComplementoryProducts.offerComplementoryProductDetails')
                    ->where('status', 1)
                    ->whereDate('offer_validity_start', '<=', $currentDate)
                    ->whereDate('offer_validity_end', '>=', $currentDate)
                    ->where('id', $offer_id)->first();
            
            if($offers == NULL){
                $response = ['res' => false, 'msg' => '* Offer is no loanger valid now.'];                
            }else{
                // Check offer had applied previously or not for single offer applied at a time.
                // $appliedOffer = Cart::where('user_id', auth()->user()->id) ->orWhere('customer_id', auth()->user()->id)->where('is_manager_41', '0')->where('applied_offer_id', '!=', NULL )->get();
                // if (!$appliedOffer->isEmpty()){
                    // foreach($appliedOffer as $aoKey=>$aoValue){
                    //     $cartProduct = Cart::where('id',$aoValue->id)->first();
                    //     if($aoValue->complementary_item == 1){
                    //         $cartProduct->delete();
                    //     }else{                
                    //         $cartProduct->applied_offer_id = null;
                    //         // $cartProduct->price = $price;
                    //         $cartProduct->save();
                    //     }                    
                    // }
                // }
                // Offer Products discount options
                $offerProducts = $offers->offerProducts;
                $rewards = 0;
                // print_r($offerProducts);die;
                // echo "<pre>"; print_r($offerProducts); die;
                if (!$offerProducts->isEmpty()) {
                    foreach ($offerProducts as $opKey => $opValue) {
                        // Fetch the cart product for the current user or customer
                        $user_id = auth()->user()->id;
                        $cartProduct = Cart::where(function ($query) use ($opValue,$user_id) {
                            $query->where('user_id', $user_id)
                                ->orWhere('customer_id', $user_id);
                        })->where('product_id', $opValue->product_id)->where('is_manager_41', '0')->first();
                        // print($user); die;
                        // Fetch product details
                        $product = Product::find($opValue->product_id); // Use find for simplicity
                        
                        if (!$product) {
                            continue; // Skip if product doesn't exist
                        }

                        // Calculate the base price with user-specific discount
                        $price = $this->normalizePrice($product->mrp ?? 0)
                            * ((100 - $discount) / 100);

                        if ($offers->offer_type == 2) { // Type 2 offer logic
                            if ($offers->value_type == 'percent') {
                                $rewards = (
                                    $this->normalizePrice($offers->offer_value ?? 0)
                                    * $this->normalizePrice($offers->discount_percent ?? 0)
                                ) / 100;
                            } else {
                                $rewards = $this->normalizePrice($offers->discount_percent ?? 0);
                            }
                        } else { // Other offer types
                            if ($opValue->discount_type == 'percent') {
                                $offerDiscount = $this->normalizePrice(
                                    $opValue->offer_discount_percent ?? 0
                                );
                                $price = $price * ((100 - $offerDiscount) / 100);
                            } else {
                                $offerPrice = $this->normalizePrice($opValue->offer_price ?? 0);
                                if($offerPrice > 0){
                                    $price = $offerPrice;
                                }                                
                            }
                        }
                        // Update cart product if it exists
                        if ($cartProduct != null) {
                            if ($offers->offer_type == 2) {
                                if($cartProduct->quantity >= $product->piece_by_carton ){
                                    $price = home_bulk_discounted_price($product,false)['price'];
                                }else{
                                    $price = home_discounted_price($product,false)['price'];
                                }
                            }
                            if($opValue->min_qty > $cartProduct->quantity){
                                $cartProduct->quantity = $opValue->min_qty;
                            }
                            $cartProduct->applied_offer_id = $offers->id;
                            $cartProduct->offer_rewards = $rewards;
                            $cartProduct->price = $price;
                            $cartProduct->save();
                        }else{
                            $req = new Request([
                                'offer_id' => $offers->offer_id,
                            ]);
                            $this->addOfferProductsToCart($req);
                        }
                    }
                    
                } else { // Handle cases when no specific offer products are provided
                    if ($offers->value_type == 'percent') {
                        $rewards = (
                            $this->normalizePrice($offers->offer_value ?? 0)
                            * $this->normalizePrice($offers->discount_percent ?? 0)
                        ) / 100;
                    } else {
                        $rewards = $this->normalizePrice($offers->discount_percent ?? 0);
                    }
                    Cart::where('user_id', auth()->user()->id)->orWhere('customer_id', auth()->user()->id)->where('is_manager_41', '0')->update(
                        [
                            'applied_offer_id'      => $offers->id,
                            'offer_rewards' => $rewards,
                        ]
                    );
                }
                // Offer Complementory Products
                $offerComplementoryProducts = $offers->offerComplementoryProducts;
                if($offerComplementoryProducts != NULL){
                    foreach($offerComplementoryProducts as $ocpKey=>$ocpValue){
                        $data = array();
                        $data['user_id'] = auth()->user()->id;
                        $data['owner_id']   = auth()->user()->id;
                        $data['product_id'] = $ocpValue->offerComplementoryProductDetails->id;
                        $data['owner_id']   = $ocpValue->offerComplementoryProductDetails->user_id;
                        $data['variation']   = $ocpValue->offerComplementoryProductDetails->slug;
                        $data['price']= '1';
                        $data['quantity']= $ocpValue->free_product_qty;
                        $data['tax']= 0;
                        $data['shipping_cost']= 0;
                        $data['product_referral_code'] = null;
                        $data['complementary_item'] = '1';
                        $data['applied_offer_id'] = $offers->id;
                        Cart::create($data);
                    }
                }
            }
            $response = ['res' => true, 'msg' => $offers->offer_name.' offer applied.'];
            // print_r($response); die;
        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;
    }

    public function removeOffer($request){
        try{
            $user = auth()->user();
            $offers = $this->removeOfferFromTable($request->offer_id);
            if(!isset($offers->offer_name)){
                $response = $offers;
            }else{
                $response = ['res' => true, 'msg' => $offers->offer_name.' offer removed.'];
            }
            
        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }        
        return $response;
    }

    public function removeOfferFromTable($offer_id){
        $user = auth()->user();
        $currentDate = now();
        $offers = Offer::with('offerProducts')
                ->where('status', 1)
                ->whereDate('offer_validity_start', '<=', $currentDate)
                ->whereDate('offer_validity_end', '>=', $currentDate)
                ->where('offer_id', $offer_id)->first();
        if($offers == NULL){
            $offers = Offer::with('offerProducts')
                ->where('status', 1)
                ->whereDate('offer_validity_start', '<=', $currentDate)
                ->whereDate('offer_validity_end', '>=', $currentDate)
                ->where('id', $offer_id)->first();
        }
        
        
        if($offers == NULL){
            // echo "remove".$offers->id; die;
            $cartProduct = Cart::where(function ($query) use($user) {
                $query->where('user_id', auth()->user()->id)
                      ->orWhere('customer_id', auth()->user()->id);
            })->where('applied_offer_id', $offer_id)->where('is_manager_41', '0')->get();
            
            if(!$cartProduct->isEmpty()){
                foreach($cartProduct as $cpKey=>$cpValue){
                    $updateCart = Cart::where('id',$cpValue->id)->first();
                    $product = Product::where('id',$cpValue->product_id)->first();
                    // $price = $product->mrp * ((100 - $user->discount) / 100);
                    if($cpValue->quantity >= $product->piece_by_carton ){
                        $price = home_bulk_discounted_price($product,false)['price'];
                    }else{
                        $price = home_discounted_price($product,false)['price'];
                    }
                    $updateCart->applied_offer_id = null;
                    $updateCart->offer_rewards = null;
                    $updateCart->price = $price;
                    $updateCart->save();
                }
                $cartProduct = Cart::where('applied_offer_id', $offer_id)
                ->where('complementary_item', '1')
                ->where('is_manager_41', '0')
                ->where(function ($query) {
                    $query->where('user_id', Auth::id())
                        ->orWhere('customer_id', Auth::id());
                })
                ->delete();
            }
            return $response = ['res' => true, 'msg' => '* Offer is no loanger valid now.'];
        }else{
            $offerProducts = $offers->offerProducts;
            if (!$offerProducts->isEmpty()) {
                foreach($offerProducts as $opKey=>$opValue){
                    $cartProduct = Cart::where(function ($query) use ($opValue,$user) {
                        $query->where('user_id', auth()->user()->id)
                            ->orWhere('customer_id', auth()->user()->id);
                    })->where('product_id', $opValue->product_id)->where('is_manager_41', '0')->first();
                    
                    $product = Product::where('id',$opValue->product_id)->first();
                    // $price = $product->mrp * ((100 - $user->discount) / 100);
                    if($cartProduct != NULL){
                        if($cartProduct->quantity >= $product->piece_by_carton ){
                            $price = home_bulk_discounted_price($product,false)['price'];
                        }else{
                            $price = home_discounted_price($product,false)['price'];
                        }
                        $cartProduct->applied_offer_id = null;
                        $cartProduct->price = $price;
                        $cartProduct->offer_rewards = null;
                        $cartProduct->save();
                    }                
                }
                $cartProduct = Cart::where('applied_offer_id', $offers->id)
                ->where('complementary_item', '1')
                ->where('is_manager_41', '0')
                ->where(function ($query) {
                    $query->where('user_id', Auth::id())
                        ->orWhere('customer_id', Auth::id());
                })
                ->delete();
            }else{
                if ($offers->value_type === 'percent') {
                    $rewards = ($offers->offer_value * ($offers->discount_percent)) / 100;
                } else {
                    $rewards = $offers->discount_percent;
                }

                $cartProduct = Cart::where('applied_offer_id', $offers->id)
                ->where('complementary_item', '1')
                ->where('is_manager_41', '0')
                ->where(function ($query) {
                    $query->where('user_id', Auth::id())
                        ->orWhere('customer_id', Auth::id());
                })
                ->delete();
                Cart::where('user_id', auth()->user()->id)->orWhere('customer_id', auth()->user()->id)->where('is_manager_41', '0')->update(
                    [
                        'applied_offer_id' => NULL,
                        'offer_rewards' => NULL,
                    ]
                );
            }    
            return $offers;
        }
    }

    public function addOfferProductsToCart(Request $request) {
        try{
            $user = auth()->user();
            $offer_id = $request->offer_id;
            $offerData=Offer::where('offer_id',$offer_id)->first();
            // Brands filter
            if (!empty($request['product_id'])) {
                $product_id_array = explode(',',$request->product_id);
            }else{
                $product_id_array = OfferProduct::where('offer_id',$offer_id)->pluck('product_id');
            }

            $currentDate = now();
            foreach($product_id_array as $pKey => $pValue){
                $product = Product::find($pValue);
                $carts   = array();
                $data    = array();
                $user_id         = auth()->user()->id;
                $data['user_id'] = $user_id;
                $carts = Cart::where(function ($query) use ($user_id) {
                    $query->where('user_id', $user_id)
                        ->orWhere('customer_id', $user_id);
                })->where('product_id', $pValue)->where('is_manager_41', '0')->get();

                $data['product_id'] = $product->id;
                $data['owner_id']   = $product->user_id;

                $str     = '';
                $tax     = $ctax     = $price     = $carton_price     = 0;
                $wmarkup = 0;

                $str = $product->slug;
                $data['variation'] = $str;

                $product_stock = $product->stocks->where('variant', $str)->where('is_manager_41', '0');
                
                //$price=calculate_discounted_price($product->mrp,false)['net_selling_price'];
                
                $userDiscount = $this->normalizePrice($user->discount ?? 0);
                $discount = ($userDiscount > 0 && $userDiscount <= 100)
                    ? $userDiscount
                    : 20;
                
                $price = $this->normalizePrice($product->mrp ?? 0)
                    * ((100 - $discount) / 100);
                $data['quantity']  = $request['quantity'];
                $data['price']     = price_less_than_50($price,false);
                $data['tax']       = $tax;
                $data['shipping_cost']         = 0;
                $data['product_referral_code'] = null;
                if ($product->cash_and_carry_item == 1) {
                    $data['cash_and_carry_item'] = '1';   // or '1' if you want string
                } else {
                    $data['cash_and_carry_item'] = '0';   // or '' if you really want empty string
                }
                $data['cash_and_carry_item'] = (string)$product->cash_and_carry_item;
                
                // Get Offer Qty
                $getOfferDetails = Offer::with(['offerProducts' => function ($q) use ($pValue) {
                        $q->where('product_id', $pValue);
                    }])
                    ->where('status', 1)
                    ->whereDate('offer_validity_start', '<=', $currentDate)
                    ->whereDate('offer_validity_end', '>=', $currentDate)
                    ->where('id', $offerData->id ?? null)
                    ->first();

                $minQty = optional(optional($getOfferDetails)->offerProducts->first())->min_qty;
                $data['quantity'] = (is_numeric($minQty) && $minQty > 0) ? (int)$minQty : 1;
                
                if ($carts && count($carts) <= 0) {
                    Cart::create($data);
                }elseif($carts[0]->quantity < $getOfferDetails->offerProducts[0]->min_qty){
                    Cart::where('id',$carts[0]->id)->where('is_manager_41', '0')->update(['quantity'=> $getOfferDetails->offerProducts[0]->min_qty]);
                }
            }
            // echo $offerData->id; die;
            // pass $offerData->id to applyOffer by merging into the Request
            $request->merge(['offer_id' => $offerData->id]);
            $result = $this->applyOffer($request);
            
            $carts   = Cart::where('user_id', auth()->user()->id)->orWhere('customer_id',auth()->user()->id)->where('is_manager_41', '0')->get();
            $response = ['res' => true, 'msg' => 'Successfully Added Product', 'data' => $carts];
        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }        
        return $response;        
    }
    
    public function abandonedCartList(Request $request)
{
    try {
        $searchDate = $request->searchDate;

        $searchManagers = !empty($request->searchManager)
            ? explode(',', $request->searchManager)
            : [];

        $searchCompanyName = !empty($request->searchCompanyName)
            ? explode(',', $request->searchCompanyName)
            : [];

        $searchByText = $request->searchByText;

        $currentUserId = auth()->user()->id;

        // Only these users can see all managers/customers
        $isSuperManager = in_array($currentUserId, [180, 169, 25606, 1]);

        /*
        |--------------------------------------------------------------------------
        | Base Query Filter
        |--------------------------------------------------------------------------
        | Super manager: all users
        | Normal manager: only users whose manager_id = logged in manager id
        */
        $userScope = function ($query) use (
            $isSuperManager,
            $currentUserId,
            $searchManagers,
            $searchCompanyName,
            $searchByText
        ) {
            if (!$isSuperManager) {
                $query->where('manager_id', $currentUserId);
            }

            // Super manager can filter by manager
            if ($isSuperManager && !empty($searchManagers)) {
                $query->whereIn('manager_id', $searchManagers);
            }

            if (!empty($searchCompanyName)) {
                $query->whereIn('company_name', $searchCompanyName);
            }

            if (!empty($searchByText)) {
                $term = '%' . $searchByText . '%';

                $query->where(function ($q) use ($term) {
                    $q->where('company_name', 'LIKE', $term)
                        ->orWhere('party_code', 'LIKE', $term);
                });
            }
        };

        /*
        |--------------------------------------------------------------------------
        | Total Cart Value
        |--------------------------------------------------------------------------
        */
        $allUsersWithCarts = User::query()
            ->where($userScope)
            ->whereHas('carts', function ($q) use ($searchDate) {
                $q->where('is_manager_41', 0);

                if (!empty($searchDate)) {
                    $q->whereDate('created_at', $searchDate);
                }
            })
            ->with(['carts' => function ($q) use ($searchDate) {
                $q->where('is_manager_41', 0);

                if (!empty($searchDate)) {
                    $q->whereDate('created_at', $searchDate);
                }
            }])
            ->get();

        $totalCartValue = $allUsersWithCarts->flatMap->carts->sum(function ($cart) {
            return (float) $cart->price * (float) $cart->quantity;
        });

        /*
        |--------------------------------------------------------------------------
        | Paginated Abandoned Cart List
        |--------------------------------------------------------------------------
        */
        $abandonedCart = User::query()
            ->where($userScope)
            ->whereHas('carts', function ($query) use ($searchDate) {
                $query->where('is_manager_41', 0);

                if (!empty($searchDate)) {
                    $query->whereDate('created_at', $searchDate);
                }
            })
            ->with([
                'carts' => function ($query) use ($searchDate) {
                    $query->where('is_manager_41', 0);

                    if (!empty($searchDate)) {
                        $query->whereDate('created_at', $searchDate);
                    }

                    $query->orderBy('created_at', 'desc')
                        ->with('product');
                }
            ])
            ->withMax(['carts' => function ($query) use ($searchDate) {
                $query->where('is_manager_41', 0);

                if (!empty($searchDate)) {
                    $query->whereDate('created_at', $searchDate);
                }
            }], 'created_at')
            ->orderByDesc('carts_max_created_at')
            ->paginate(15);

        $response = [
            'res' => true,
            'msg' => 'Successfully Get List',
            'totalCartValue' => $totalCartValue,
            'data' => $abandonedCart,
        ];

    } catch (\Exception $e) {
        $errorCode = $e->getCode();

        if ($errorCode == 23000) {
            $errorMessage = __("direct link already exists");
        } else {
            $errorMessage = $e->getMessage();
        }

        $response = [
            'res' => false,
            'msg' => $errorMessage,
            'data' => $errorCode,
        ];
    }

    return $response;
}
    
    public function abandonedCartCompanyList(Request $request) {
        try{
            
            $companyNames = User::whereHas('carts') // Only users who have carts
            ->with('carts') // Eager load carts if needed
            ->select('company_name')
            ->orderBy('company_name','ASC')
            ->distinct()
            ->get();
            
            $response = ['res' => true, 'msg' => 'Successfully Get Company List', 'data'=>$companyNames];
        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }        
        return $response;
    }
        
    /**
     * Save Abandoned Cart Remark
     *
     * @param array $request
     * @return array
     */
    public function addAbandonedCartRemark($request) : array
    {
        try{
            $manager = auth()->user();
            $data = array();
            $data['product_id']= $request['product_id'];
            $data['manager_id']= $manager->id;
            $data['remark_description']= $request['remark_description'];
            $data['user_id']= $request['user_id'];
            $data['cart_id'] = $request['cart_id'];
            Remark::create($data);
            $response =['res' => true,'msg' => 'Remarks added.' ];
        } catch (Exception $e) {
            $errorMessage = $e->getMessage();//"something went wrong, please
            $response = ['res' => false, 'msg' => $errorMessage];
        }
        
        return $response;
    }

    /**
     * Save Abandoned Cart Remark
     *
     * @param array $request
     * @return array
     */
    public function abandonedCartDeleteRecord($request) : array
    {
        try{
            $manager = auth()->user();
            $data = array();
            $data['id']= explode(',',$request['cart_id']);
            Remark::whereIn('id', $data['id'])->delete();
            $response =['res' => true,'msg' => 'Record deleted.' ];
        } catch (Exception $e) {
            $errorMessage = $e->getMessage();//"something went wrong, please
            $response = ['res' => false, 'msg' => $errorMessage];
        }
        
        return $response;
    }

    /**
     * Abandoned Cart Send WhatsApp
     *
     * @param array $request
     * @return array
     */
    public function abandonedCartSendWhatsApp(Request $request) : array {
        try {
            $user = auth()->user();
            $userId = auth()->user()->id;
            $selected_user_id = $request->has('selected_user_id')? $request->selected_user_id : '';
            $userIds = explode(',',$selected_user_id);
            if (count($userIds) > 0 AND $userIds[0]!= "") {
                foreach ($userIds as $userId) {
                    $user = User::where('id', $userId)->first();
                    // print_r($user);die;

                    // Retrieve manager's information
                    $manager = DB::table('users')
                    ->select('name', 'phone')
                    ->where('id', $user->manager_id)
                    ->first();

                    // Example of sending WhatsApp messages
                    $cartItems = DB::table('carts')
                    ->join('products', 'carts.product_id', '=', 'products.id')
                    ->select('products.name as product_name', 'carts.quantity')
                    ->where('carts.user_id', $userId)
                    ->get();
        
                    $itemCount = $cartItems->count();                    
                        $name = $user->company_name;
                        $randomNumber = rand(1000, 9999); // Generates a random number between 1000 and 9999
                        $file_url=$this->invoice_file_path_abandoned_cart($userId,$randomNumber);

                        $file_name="Abandoned Cart";
                        $multipleItems = [
                            'name' => 'utility_abandoned_cart', // Replace with your template name, e.g., 'abandoned_cart_template'
                            'language' => 'en_US', // Replace with your desired language code
                            'components' => [
                                [
                                    'type' => 'header',
                                    'parameters' => [
                                        ['type' => 'document', 'document' => ['link' => $file_url,'filename' => $file_name,]],
                                    ],
                                ],
                                [
                                    'type' => 'body',
                                    'parameters' => [
                                        ['type' => 'text', 'text' => $name],
                                        ['type' => 'text', 'text' => $itemCount], // Second variable (Total Count)
                                    ],
                                ],
                            ],
                        ];

                        $this->WhatsAppService = new WhatsAppService();
                        // $response = $this->WhatsAppService->sendTemplateMessage('+919804722029', $multipleItems);
                        $response = $this->WhatsAppService->sendTemplateMessage($user->phone, $multipleItems);
                        $response1 = $this->WhatsAppService->sendTemplateMessage($manager->phone, $multipleItems);
                        // //$response2 = $this->WhatsAppService->sendTemplateMessage('+919894753728', $multipleItems);
                        // return redirect()->back()->with('status', 'WhatsApp messages sent successfully!');
                        $response =['res' => true,'msg' => 'WhatsApp messages sent successfully!' ];
                }
                $response =['res' => true,'msg' => 'WhatsApp messages sent successfully!' ];
            }else{
                $response =['res' => False,'msg' => 'User list empty.' ];
            }            
        } catch (Exception $e) {
            $errorMessage = $e->getMessage();//"something went wrong, please
            $response = ['res' => false, 'msg' => $errorMessage];
        }        
        return $response;
    }

    /**
     * Apply M Coin
     *
     * @param array $request
     * @return array
     */
    public function applyMCoin(Request $request): array
    {
        try {
            $request->validate([
                'applied_m_coins' => 'required|numeric|min:1',
            ]);

            $userId = auth()->user()->id;
            $partyCode = auth()->user()->party_code;
            $requestedCoins = (float) $request->applied_m_coins;

            $getDrMCoinSum = (float) MCoin::where('user_id', $userId)
                ->where('dr_or_cr', 'dr')
                ->sum('coins');

            $getCrMCoinSum = (float) MCoin::where('user_id', $userId)
                ->where('dr_or_cr', 'cr')
                ->sum('coins');

            $mCoinBalance = $getCrMCoinSum - $getDrMCoinSum;
            $getAppliedCoins = AppliedMCoin::where('user_id', $userId)->first();

            if ($mCoinBalance < config('app.m_coin_redeem_point')) {
                return ['res' => false, 'msg' => "You didn't have enough coins to redeem."];
            }

            if ($requestedCoins > $mCoinBalance) {
                return ['res' => false, 'msg' => "Your entered coins is greater than you have."];
            }

            if (!$getAppliedCoins) {
                AppliedMCoin::create([
                    'user_id'    => $userId,
                    'party_code' => $partyCode,
                    'coins'      => $requestedCoins,
                ]);

                return ['res' => true, 'msg' => 'Your coins had applied.'];
            }

            $alreadyApplied = (float) $getAppliedCoins->coins;
            $tempMCoin = $alreadyApplied + $requestedCoins;

            if ($tempMCoin <= $mCoinBalance) {
                $getAppliedCoins->coins = $tempMCoin;
                $getAppliedCoins->save();

                return ['res' => true, 'msg' => 'Your coins had applied.'];
            }

            return ['res' => false, 'msg' => 'You do not have enough coins.'];

        } catch (\Throwable $e) {
            return ['res' => false, 'msg' => $e->getMessage()];
        }
    }

    /**
     * Get M Coin
     *
     * @param array $request
     * @return array
     */
    public function getMCoin(Request $request) {
        try{
            $userId = auth()->user()->id;
            $partyCode = auth()->user()->party_code;
            $getAppliedCoins = AppliedMCoin::where('user_id', $userId)->first();
            $response = ['res' => true, 'msg' => 'Successfully Get User M Coin', 'data'=>$getAppliedCoins];
        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }        
        return $response;
    }

    /**
     * Remove M Coin
     *
     * @param array $request
     * @return array
     */
    public function removeMCoin(Request $request)
    {
        try {
            $userId = auth()->id();
            $deletedCount = AppliedMCoin::where('user_id', $userId)->delete();
            return [
                'res'  => true,
                'msg'  => $deletedCount > 0
                    ? 'Successfully deleted M Coin'
                    : 'No applied M Coin found',
                'data' => $deletedCount,
            ];
        } catch (\Exception $e) {
            $errorCode = $e->getCode();

            return [
                'res'  => false,
                'msg'  => $errorCode == 23000
                    ? __("direct link already exists")
                    : $e->getMessage(),
                'data' => $errorCode,
            ];
        }
    }

    /**
     * Get Available M Coin
     *
     * @param array $request
     * @return array
     */
    public function getAvailableMCoin(Request $request)
    {
        try {
            $userId = auth()->id();

            $getDrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'dr')->sum('coins');
            $getCrMCoinSum = MCoin::where('user_id', auth()->user()->id)->where('dr_or_cr', 'cr')->sum('coins');
            $availableMCoinBalance = $getCrMCoinSum - $getDrMCoinSum;

            $getAppliedCoins = AppliedMCoin::where('user_id', auth()->user()->id)->first();
            $appliedMCoinBalanceInInr = 0;
            $coins = 0;
            if($getAppliedCoins){
                $availableMCoinBalance = (float)$availableMCoinBalance - (float)$getAppliedCoins->coins;
                $appliedMCoinBalanceInInr = number_format((float)$getAppliedCoins->coins / (float)config('app.m_coin_redeem_point'),2);
                $coins = $getAppliedCoins->coins;
            }

            return [
                'res'  => true,
                'availableMCoinBalance' => $availableMCoinBalance,
            ];
        } catch (\Exception $e) {
            $errorCode = $e->getCode();

            return [
                'res'  => false,
                'msg'  => $errorCode == 23000
                    ? __("direct link already exists")
                    : $e->getMessage(),
                'data' => $errorCode,
            ];
        }
    }

    /** --------------------- Private Functions For this service --------------------------- **/ 
    private function calculatePayableAmount($from_where){
        try{
            $user = auth()->user();
            $cartItems = Cart::with('product')->where('user_id',auth()->user()->id)->orWhere('customer_id',auth()->user()->id)->where('is_manager_41', '0')->get();
            // Calculate payable amount.
            // echo auth()->user()->id;
            $calculationResponse = $this->statementApiService->calculateForOneCompany(auth()->user()->id, $from_where);
            // Decode the JSON response to an array
            $calculationResponse = $calculationResponse->getData(true);
            $overdueAmount = $calculationResponse['overdueAmount'];
            $dueAmount = $calculationResponse['dueAmount'];

            $total = 0;
            $cash_and_carry_item_flag = 0;
            $cashAndCarryItemSubtotal = 0;
            $normal_item_flag = 0;
            $normalItemSubtotal = 0;
            $applied_offer_id = 0;
            $offer_rewards = 0;
            foreach($cartItems as $key => $value){
                if($value['cash_and_carry_item'] == 1 && $user->credit_days > 0){
                    $cash_and_carry_item_flag = 1;
                    $cashAndCarryItemSubtotal += $value['price'] * $value['quantity'];
                }else{
                    $normal_item_flag = 1;
                    // $normalItemSubtotal += $value['price'] * $value['quantity'];
                    $total += $value['price'] * $value['quantity'];
                }
                $normalItemSubtotal += $value['price'] * $value['quantity'];
                if($value['applied_offer_id'] != NULL OR $value['applied_offer_id']!= ""){
                    $applied_offer_id = $value['applied_offer_id'];
                }
                $offer_rewards = ($offer_rewards == 0) ? $value['offer_rewards'] : $offer_rewards;
            }

            $credit_limit = $user->credit_limit;
            $current_limit = $dueAmount - $overdueAmount;
            $currentAvailableCreditLimit = $credit_limit - $current_limit;
            
            //-------------------------- This is for case 2 ------------------------------
            if($current_limit == 0){        
                if($total > $currentAvailableCreditLimit){
                    $exceededAmount = ($total - $currentAvailableCreditLimit) + $overdueAmount;
                }else{
                    $exceededAmount = $overdueAmount;
                }

            }else{
                if($total > $currentAvailableCreditLimit)
                {
                    $exceededAmount = ($total - $currentAvailableCreditLimit) + $overdueAmount;
                }else{
                    $exceededAmount = $overdueAmount;
                }
            }
            //----------------------------------------------------------------------------
            $payableAmount = $exceededAmount + $cashAndCarryItemSubtotal;
            $creditLimitExcessAmount = max(0, $exceededAmount - $overdueAmount);
            $otherItemSubtotal = max(0, $normalItemSubtotal - $cashAndCarryItemSubtotal);
            
            $response = ['res' => true, 'payable_amount' => $payableAmount, 'cash_and_carry_item_subtotal' => $cashAndCarryItemSubtotal, 'normal_item_subtotal' => $normalItemSubtotal, 'over_due_amount' => $overdueAmount, 'credit_limit_excess_amount' => $creditLimitExcessAmount, 'other_item_subtotal_amount' => $otherItemSubtotal ];
        } catch (\Exception $e) {
            $errorCode = $e->getCode();
            if ($errorCode == 23000) {
                $errorMessage = __("direct link already exists");
            } else {
                $errorMessage = $e->getMessage();//"something went wrong, please try again";
            }
            $response = ['res' => false, 'msg' => $errorMessage, 'data' => $errorCode];
        }
        return $response;
    }

    
    private function iciciPaymentQrCodeGenerater($amount = "", $billNumber = "")
    {
        try {
            $user = auth()->user();
            if (!$user) {
                throw new \RuntimeException('User is not authenticated.');
            }
            $amount = number_format((float) $amount, 2, '.', '');
            if ((float) $amount < 1) {
                return response()->json([
                    'res' => false,
                    'qrCodeUrl' => '',
                    'merchantTranId' => '',
                    'msg' => 'Amount must be at least ₹1.',
                ], 422);
            }
    
            /*
            |--------------------------------------------------------------------------
            | ICICI Configuration
            |--------------------------------------------------------------------------
            */
    
            $mid = config('services.icici.merchant_id');
            $vpa = config('services.icici.vpa');
            $merchantName = config('services.icici.merchant_name');
            $terminalId = config('services.icici.terminal_id');
            $apiBaseUrl = config('services.icici.api_url_qr');
            
            \Log::info('ICICI ENV Configuration Check', [
                'MERCHANT_ID' => !empty($mid) ? 'SET' : 'MISSING',
                'VPA' => !empty($vpa) ? 'SET' : 'MISSING',
                'MARCHANT_NAME' => !empty($merchantName) ? 'SET' : 'MISSING',
                'TERMINAL_ID' => !empty($terminalId) ? 'SET' : 'MISSING',
                'API_URL_QR' => !empty($apiBaseUrl) ? 'SET' : 'MISSING',
            ]);
    
            if (
                empty($mid) ||
                empty($vpa) ||
                empty($merchantName) ||
                empty($terminalId) ||
                empty($apiBaseUrl)
            ) {
                throw new \RuntimeException(
                    'ICICI QR configuration is missing in the environment.'
                );
            }
    
            $api_url = $apiBaseUrl . $mid;
            $merchantTranId = uniqid();
    
            /*
            |--------------------------------------------------------------------------
            | Prepare Payload
            |--------------------------------------------------------------------------
            */
    
            $payload = json_encode([
                'merchantId' => $mid,
                'terminalId' => $terminalId,
                'amount' => $amount,
                'merchantTranId' => $merchantTranId,
                'billNumber' => $billNumber,
                'validatePayerAccFlag' => 'N',
            ], JSON_THROW_ON_ERROR);
    
            /*
            |--------------------------------------------------------------------------
            | Encrypt Request
            |--------------------------------------------------------------------------
            */
    
            $publicKeyPath = storage_path(
                'pay/public/key/rsa_apikey.txt'
            );
    
            $privateKeyPath = storage_path(
                'pay/private/key/private_cer.pem'
            );
    
            if (!is_readable($publicKeyPath)) {
                throw new \RuntimeException(
                    'ICICI public key file is missing or not readable.'
                );
            }
    
            if (!is_readable($privateKeyPath)) {
                throw new \RuntimeException(
                    'ICICI private key file is missing or not readable.'
                );
            }
    
            $encrypted_payload = $this->encrypt_payload(
                $payload,
                $publicKeyPath
            );
    
            if (
                !is_string($encrypted_payload) ||
                trim($encrypted_payload) === ''
            ) {
                throw new \RuntimeException(
                    'ICICI payload encryption returned empty or invalid data.'
                );
            }
    
            /*
            |--------------------------------------------------------------------------
            | Send Request To ICICI
            |--------------------------------------------------------------------------
            */
    
            \Log::info('ICICI QR Request Started', [
                'bill_number' => $billNumber,
                'amount' => $amount,
                'merchantTranId' => $merchantTranId,
            ]);
    
            $response = $this->send_api_request(
                $api_url,
                $encrypted_payload
            );
    
            /*
            |--------------------------------------------------------------------------
            | Validate Raw API Response
            |--------------------------------------------------------------------------
            */
    
            \Log::info('ICICI Raw Response Debug', [
                'bill_number' => $billNumber,
                'response_type' => gettype($response),
                'is_empty' => empty($response),
                'length' => is_string($response)
                    ? strlen($response)
                    : null,
            ]);
    
            if (
                !is_string($response) ||
                trim($response) === ''
            ) {
                throw new \RuntimeException(
                    'ICICI API returned an empty or non-string response.'
                );
            }
    
            /*
            |--------------------------------------------------------------------------
            | Decrypt ICICI Response
            |--------------------------------------------------------------------------
            */
    
            $decrypted_response = $this->decrypt_response(
                $response,
                $privateKeyPath
            );
    
            \Log::info('ICICI Decryption Debug', [
                'bill_number' => $billNumber,
                'response_type' => gettype($decrypted_response),
                'is_empty' => empty($decrypted_response),
                'length' => is_string($decrypted_response)
                    ? strlen($decrypted_response)
                    : null,
            ]);
    
            if (
                !is_string($decrypted_response) ||
                trim($decrypted_response) === ''
            ) {
                throw new \RuntimeException(
                    'ICICI decryption failed: empty or non-string response.'
                );
            }
    
            /*
            |--------------------------------------------------------------------------
            | Decode ICICI JSON Response
            |--------------------------------------------------------------------------
            */
    
            try {
    
                $response_data = json_decode(
                    $decrypted_response,
                    true,
                    512,
                    JSON_THROW_ON_ERROR
                );
    
            } catch (\JsonException $e) {
    
                \Log::error('ICICI Invalid JSON Response', [
                    'bill_number' => $billNumber,
                    'json_error' => $e->getMessage(),
                    'response_length' => strlen($decrypted_response),
                ]);
    
                throw new \RuntimeException(
                    'ICICI returned invalid JSON: ' . $e->getMessage(),
                    0,
                    $e
                );
            }
    
            if (!is_array($response_data)) {
                throw new \RuntimeException(
                    'ICICI decrypted response is not a JSON object.'
                );
            }
    
            /*
            |--------------------------------------------------------------------------
            | Log ICICI Response
            |--------------------------------------------------------------------------
            */
    
            \Log::info('ICICI QR Decrypted Response', [
                'bill_number' => $billNumber,
                'success' => $response_data['success'] ?? null,
                'response_code' => $response_data['responseCode'] ?? null,
                'message' => $response_data['message'] ?? null,
            ]);
    
            /*
            |--------------------------------------------------------------------------
            | Check ICICI Response Status
            |--------------------------------------------------------------------------
            */
    
            $isSuccess = filter_var(
                $response_data['success'] ?? false,
                FILTER_VALIDATE_BOOLEAN
            );
    
            if (!$isSuccess) {
    
                \Log::error('ICICI QR API Rejected Request', [
                    'bill_number' => $billNumber,
                    'response_code' => $response_data['responseCode'] ?? null,
                    'message' => $response_data['message'] ?? null,
                ]);
    
                throw new \RuntimeException(
                    'ICICI QR API rejected the request: ' .
                    ($response_data['message'] ?? 'Unknown API error')
                );
            }
    
            /*
            |--------------------------------------------------------------------------
            | Validate Required Response Fields
            |--------------------------------------------------------------------------
            */
    
            $refId = $response_data['refId'] ?? null;
    
            $responseTerminalId = $response_data['terminalId'] ?? null;
    
            if (empty($refId) || empty($responseTerminalId)) {
    
                throw new \RuntimeException(
                    'ICICI success response is missing refId or terminalId.'
                );
            }
    
            /*
            |--------------------------------------------------------------------------
            | Generate UPI Payment URL
            |--------------------------------------------------------------------------
            */
    
            $currency = 'INR';
    
            // Preserving your existing terminalId -> mc mapping.
            $mccCode = $responseTerminalId;
    
            $upiUrl = 'upi://pay?' . http_build_query([
                'pa' => $vpa,
                'pn' => $merchantName,
                'tr' => $refId,
                'am' => $amount,
                'cu' => $currency,
                'mc' => $mccCode,
            ], '', '&', PHP_QUERY_RFC3986);
    
            /*
            |--------------------------------------------------------------------------
            | Generate QR Code URL
            |--------------------------------------------------------------------------
            */
    
            $qrCodeUrl = 'https://quickchart.io/qr?text=' .
                rawurlencode($upiUrl) .
                '&size=250';
    
            /*
            |--------------------------------------------------------------------------
            | Save Payment History
            |--------------------------------------------------------------------------
            */
    
            $paymentHistoryData = [];
    
            $paymentHistoryData['qrCodeUrl'] = $qrCodeUrl;
            $paymentHistoryData['user_id'] = $user->id;
            $paymentHistoryData['party_code'] = $user->party_code;
            $paymentHistoryData['bill_number'] = $billNumber;
            $paymentHistoryData['merchantId'] = $mid;
            $paymentHistoryData['subMerchantId'] = $mid;
            $paymentHistoryData['terminalId'] = $responseTerminalId;
            $paymentHistoryData['merchantTranId'] = $merchantTranId;
            $paymentHistoryData['refId'] = $refId;
            $paymentHistoryData['merchantName'] = $merchantName;
            $paymentHistoryData['vpa'] = $vpa;
            $paymentHistoryData['amount'] = $amount;
            $paymentHistoryData['api_name'] = 'QR_CODE';
    
            PaymentHistory::create($paymentHistoryData);
    
            /*
            |--------------------------------------------------------------------------
            | Success Response
            |--------------------------------------------------------------------------
            */
    
            \Log::info('ICICI QR Generated Successfully', [
                'bill_number' => $billNumber,
                'merchantTranId' => $merchantTranId,
            ]);
    
            return response()->json([
                'res' => true,
                'qrCodeUrl' => $qrCodeUrl,
                'merchantTranId' => $merchantTranId,
            ]);
    
        } catch (\Throwable $e) {
    
            /*
            |--------------------------------------------------------------------------
            | Error Logging
            |--------------------------------------------------------------------------
            */
    
            \Log::error('ICICI QR Code Generation Failed', [
                'bill_number' => $billNumber,
                'amount' => $amount,
                'error' => $e->getMessage(),
                'file' => $e->getFile(),
                'line' => $e->getLine(),
            ]);
    
            /*
            |--------------------------------------------------------------------------
            | Error Response
            |--------------------------------------------------------------------------
            */
    
            return response()->json([
                'res' => false,
                'qrCodeUrl' => '',
                'merchantTranId' => '',
                'msg' => $e->getMessage(),
            ], 500);
        }
    }
    
    public function testIciciPaymentQr(Request $request)
    {
        $validated = $request->validate([
            'amount' => ['required', 'numeric', 'min:1'],
            'billNumber' => ['required', 'string', 'max:100'],
        ]);
    
        return $this->iciciPaymentQrCodeGenerater(
            $validated['amount'],
            $validated['billNumber']
        );
    }

    private function encrypt_payload($payload, $public_key_path){
        // Load the public key from the file
        $public_key = file_get_contents($public_key_path);
  
        // Variable to hold the encrypted result
        $encrypted = '';
  
        // Encrypt the payload using the public key and PKCS1 padding
        $encryption_successful = openssl_public_encrypt($payload, $encrypted, $public_key, OPENSSL_PKCS1_PADDING);
  
        // Check if encryption was successful
        if ($encryption_successful) {
            // Base64 encode the encrypted payload
            return base64_encode($encrypted);
        } else {
            return 'Encryption failed';  // Handle encryption failure
        }
    }
  
    private function send_api_request($url, $encrypted_payload) {
        // Initialize cURL
        $ch = curl_init();
  
        // Set the cURL options
        curl_setopt($ch, CURLOPT_URL, $url);
        curl_setopt($ch, CURLOPT_POST, 1);
        curl_setopt($ch, CURLOPT_POSTFIELDS, $encrypted_payload);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
  
        // Set headers
        curl_setopt($ch, CURLOPT_HTTPHEADER, [
            'accept: */*',
            'accept-encoding: *',
            'accept-language: en-US,en;q=0.8,hi;q=0.6',
            'cache-control: no-cache',
            'connection: keep-alive',
            'content-length: ' . strlen($encrypted_payload),
            'content-type: text/plain;charset=UTF-8',
            'apikey:MA0n7fMDpGA3PlM5yGsn4uxATlu7yWfA'
        ]);
  
        // Execute the cURL request and fetch response
        $response = curl_exec($ch);
  
        // Check for errors
        if ($response === false) {
            $response = curl_error($ch);
        }
  
        // Close cURL
        curl_close($ch);
  
        // Return the response
        return $response;
    }

    private function decrypt_response($encrypted_response, $private_key_path){
        // Load the private key from the file
        $private_key = file_get_contents($private_key_path);
  
        // Decode the base64-encoded encrypted response
        $decoded_response = base64_decode($encrypted_response);
  
        // Variable to hold the decrypted response
        $decrypted = '';
  
        // Decrypt the response using the private key and PKCS1 padding
        $decryption_successful = openssl_private_decrypt($decoded_response, $decrypted, $private_key, OPENSSL_PKCS1_PADDING);
  
        // Check if decryption was successful
        if ($decryption_successful) {
            return $decrypted;  // Return the decrypted response
        } else {
            return 'Decryption failed';  // Handle decryption failure
        }
    }

    private function generatePaymentUrl($order_code, $payment_for){
        // Create a new request instance and populate it with data
        $request = new Request([
            'party_code' => $order_code, // Pass the order code (should be acc_code from the address table)
            'payment_for' => $payment_for // due_amount->1, overdue_amount->2, custom_amount->3
        ]);

        // // Call the generateUrl method and return the response
        // return $this->generateUrl($request);

        $data = json_decode($this->generateUrl($request), true);
        return $data['url'] ?? '';  // Return the generated URL or an empty string if it fails
    }

    private function generateUrl(Request $request){
		$party_code = encrypt($request->party_code); // Partycode should ne address tables acc_code
		$payment_for = encrypt($request->payment_for); // due_amount->1, overdue_amount->2, custom_amount->3

		$url=env('SITE_URL').'/pay-amount/'.$payment_for.'/'.$party_code;
        $currentMonth = date('m');
        $currentYear = date('Y');
		if ($currentMonth >= 4) {
            $fy_form_date = date('Y-04-01'); // Start of financial year
            $fy_to_date = date('Y-03-31', strtotime('+1 year')); // End of financial year (next year)
        } else {
            $fy_form_date = date('Y-04-01', strtotime('-1 year')); // Previous year April
            $fy_to_date = date('Y-03-31'); // Current year March
        }
        $from_date = $fy_form_date;
        $to_date = $fy_to_date;
		if($request->payment_for != 'payable_amount'){
			$userAddressData = Address::where('acc_code',$request->party_code)->first();
			$userData = User::where('id', $userAddressData->user_id)->first();
		}

		if($request->payment_for == 'due_amount'){
			$dueAmount = 0;
			$headers = [
				'authtoken' => '65d448afc6f6b',
			];
			$body = [
                'party_code' => $request->party_code,
                'from_date' => $from_date,
                'to_date' =>  $to_date,
            ];
            
            $due_response = Http::withHeaders($headers)->post('https://saleszing.co.in/itaapi/getclientstatement.php', $body);
            \Log::info('Received response from Salzing API For payment Url Due Calculation', [
                'status' => $due_response->status(),
                'party_code' =>  $request->party_code,
                'body' => $due_response->body()
            ]);
			$getDueData = $due_response->json();
			if(!empty($getDueData) AND isset($getDueData['data']) AND !empty($getDueData['data'])){				
				$getDueData = $getDueData['data'];				
				foreach($getDueData as $gKey=>$gValue){
					if($gValue['ledgername'] == "Opening b/f..."){
					}else if($gValue['ledgername'] == "closing C/f..."){
						if($gValue['dramount'] != "0.00"){
							$dueAmount = $gValue['dramount'];
						}else{
							$dueAmount = $gValue['cramount'];
						}
					}
				}
			}
			if($dueAmount < 0){
				$dueAmount = 0;
			}
			$getPaymenyUrl = PaymentUrl::where('party_code',$request->party_code)->where('payment_for',$request->payment_for)->get();
			if(!empty($getPaymenyUrl)){
				PaymentUrl::where('party_code',$request->party_code)->where('payment_for',$request->payment_for)->delete();
			}
			$insertArray = array();
			$insertArray['party_code'] = $request->party_code;
			$insertArray['payment_for'] = $request->payment_for;
			$insertArray['amount'] = $dueAmount;
			$insertValue = PaymentUrl::create($insertArray);

			// Update data with the generated URL
			$insertValue->url = $url =  env('SITE_URL') . '/pay-amount/' . $payment_for . '/' . $party_code . '/' . encrypt($insertValue->id);
			$insertValue->save();
		}

		if($request->payment_for == 'overdue_amount'){
			$overdueAmount = 0;
			$headers = [
				'authtoken' => '65d448afc6f6b',
			];
			$body = [
                'party_code' => $request->party_code,
                'from_date' => $from_date,
                'to_date' =>  $to_date,
            ];
            
            $overdue_response = Http::withHeaders($headers)->post('https://saleszing.co.in/itaapi/getclientstatement.php', $body);
            \Log::info('Received response from Salzing API For Paymeny Url Overdue Calculation', [
                'status' => $overdue_response->status(),
                'party_code' =>  $request->party_code,
                'body' => $overdue_response->body()
            ]);
			$getOverdueData = $overdue_response->json();
			if(!empty($getOverdueData) AND isset($getOverdueData['data']) AND !empty($getOverdueData['data'])){				
				$getOverdueData = $getOverdueData['data'];
				$closingBalanceResult = array_filter($getOverdueData, function ($entry) {
					return isset($entry['ledgername']) && $entry['ledgername'] === 'closing C/f...';
				});
				$closingEntry = reset($closingBalanceResult);
				$cloasingDrAmount = $closingEntry['dramount'];
				$cloasingCrAmount = $closingEntry['cramount'];          
				$overdueDateFrom = date('Y-m-d', strtotime('-' . $userData->credit_days . ' days'));
				if($cloasingCrAmount > 0){
					$drBalanceBeforeOVDate = 0;
					$crBalanceBeforeOVDate = 0;
					$getOverdueData = array_reverse($getOverdueData);
					foreach($getOverdueData as $ovKey=>$ovValue){
						if($ovValue['ledgername'] != 'closing C/f...'){
							if(strtotime($ovValue['trn_date']) > strtotime($overdueDateFrom)){
								// $drBalanceBeforeOVDate += $ovValue['dramount'];
								$crBalanceBeforeOVDate += $ovValue['cramount'];
							}else{
								$drBalanceBeforeOVDate += $ovValue['dramount'];
								$crBalanceBeforeOVDate += $ovValue['cramount'];
							}
						}
					}
					$overdueAmount = $temOverDueBalance = $drBalanceBeforeOVDate - $crBalanceBeforeOVDate;
				}
			}
			$getPaymenyUrl = PaymentUrl::where('party_code',$request->party_code)->where('payment_for',$request->payment_for)->get();
			if(!empty($getPaymenyUrl)){
				PaymentUrl::where('party_code',$request->party_code)->where('payment_for',$request->payment_for)->delete();
			}
			$insertArray = array();
			$insertArray['party_code'] = $request->party_code;
			$insertArray['payment_for'] = $request->payment_for;
			$insertArray['amount'] = $overdueAmount;
			$insertValue = PaymentUrl::create($insertArray);
			// Update data with the generated URL
			$insertValue->url = $url =  env('SITE_URL') . '/pay-amount/' . $payment_for . '/' . $party_code . '/' . encrypt($insertValue->id);
			$insertValue->save();
		}
		
		if($request->payment_for == 'custom_amount'){
			$overdueAmount = 0;
			
			$insertArray = array();
			$insertArray['party_code'] = $request->party_code;
			$insertArray['payment_for'] = $request->payment_for;
			$insertArray['amount'] = "";
			$insertValue = PaymentUrl::create($insertArray);
			// Update data with the generated URL
			$insertValue->url = $url =  env('SITE_URL') . '/pay-amount/' . $payment_for . '/' . $party_code . '/' . encrypt($insertValue->id);
			$insertValue->save();
		}

		if($request->payment_for == 'payable_amount'){
			
			$getPaymentHistory = PaymentHistory::where('bill_number', $request->party_code)->orderBy('id', 'desc')->first();

			$getPaymenyUrl = PaymentUrl::where('party_code',$request->party_code)->where('payment_for',$request->payment_for)->get();
			if(!empty($getPaymenyUrl)){
				PaymentUrl::where('party_code',$request->party_code)->where('payment_for',$request->payment_for)->delete();
			}
			$insertArray = array();
			$insertArray['party_code'] = $request->party_code;
			$insertArray['payment_for'] = $request->payment_for;
			$insertArray['amount'] = $getPaymentHistory->amount;
			$insertArray['qrCodeUrl'] = $getPaymentHistory->qrCodeUrl;
			$insertValue = PaymentUrl::create($insertArray);			
			// Update data with the generated URL
			$insertValue->url = $url =  env('SITE_URL').'/pay-amount/'.$payment_for.'/'.$party_code.'/'.encrypt($insertValue->id);
            // $insertValue->url = $url =  env('SITE_URL') . '/pay-amount/' . $request->payment_for . '/' . $request->party_code . '/' . $insertValue->id;
			$insertValue->save();
		}
		
		return response()->json(['url' => $url]);
	}

    
    private function invoice_file_path($id)
    {
        $direction      = 'ltr';
        $text_align     = 'left';
        $not_text_align = 'right';
        $font_family    = "'Roboto','sans-serif'";
        $config         = [];
    
        /*
        |--------------------------------------------------------------------------
        | Get Order With Product Details
        |--------------------------------------------------------------------------
        */
    
        $order = Order::with('orderDetails.product')->findOrFail($id);
    
        $client_address = Address::where(
            'id',
            $order->address_id
        )->first();
    
        /*
        |--------------------------------------------------------------------------
        | Prepare Product Thumbnail Images For PDF
        |--------------------------------------------------------------------------
        */
    
        $productImages = [];
    
        // Get thumbnail_img upload IDs from order products.
        $thumbnailIds = $order->orderDetails
            ->map(function ($detail) {
                return optional($detail->product)->thumbnail_img;
            })
            ->filter(function ($id) {
                return is_numeric($id) && (int) $id > 0;
            })
            ->map(function ($id) {
                return (int) $id;
            })
            ->unique()
            ->values()
            ->all();
    
        // Fetch all upload records together.
        $uploads = empty($thumbnailIds)
            ? collect()
            : \Illuminate\Support\Facades\DB::table('uploads')
                ->whereIn('id', $thumbnailIds)
                ->get()
                ->keyBy('id');
    
        $publicRoot = realpath(public_path());
    
        foreach ($order->orderDetails as $detail) {
    
            $product = $detail->product;
    
            if (!$product) {
                continue;
            }
    
            $thumbnailId = $product->thumbnail_img;
    
            if (
                empty($thumbnailId) ||
                !is_numeric($thumbnailId)
            ) {
                \Log::warning('Order PDF thumbnail ID missing', [
                    'product_id' => $product->id,
                    'part_no' => $product->part_no,
                ]);
    
                continue;
            }
    
            $upload = $uploads->get((int) $thumbnailId);
    
            if (!$upload || empty($upload->file_name)) {
    
                \Log::warning('Order PDF upload record missing', [
                    'product_id' => $product->id,
                    'thumbnail_id' => $thumbnailId,
                ]);
    
                continue;
            }
    
            /*
            |--------------------------------------------------------------------------
            | Resolve Local Image Path
            |--------------------------------------------------------------------------
            */
    
            $relativePath = ltrim(
                str_replace('\\', '/', $upload->file_name),
                '/'
            );
    
            // Handle paths stored with a public/ prefix.
            if (strpos($relativePath, 'public/') === 0) {
                $relativePath = substr($relativePath, 7);
            }
            
            \Log::info('Order PDF Path Debug', [
                'product_id' => $product->id,
                'part_no' => $product->part_no,
                'thumbnail_id' => $thumbnailId,
                'file_name' => $relativePath,
                'laravel_public_path' => public_path(),
                'main_public_path' => '/home/mazingbusiness/public_html/public',
            
                'product_image_exists' => is_file(
                    '/home/mazingbusiness/public_html/public/' . $relativePath
                ),
            
                'product_image_readable' => is_readable(
                    '/home/mazingbusiness/public_html/public/' . $relativePath
                ),
            ]);
    
            /*
            |--------------------------------------------------------------------------
            | Resolve Product Image From Correct Upload Directory
            |--------------------------------------------------------------------------
            */
            
            $imagePath = null;
            
            $possiblePaths = [
                // Laravel project's public directory
                public_path($relativePath),
            
                // Main website public directory
                '/home/mazingbusiness/public_html/public/' . $relativePath,
            
                // Laravel public storage
                storage_path('app/public/' . $relativePath),
            ];
            
            foreach ($possiblePaths as $path) {
            
                if (is_file($path) && is_readable($path)) {
                    $imagePath = $path;
                    break;
                }
            }
            
            if (!$imagePath) {
            
                \Log::warning('Order PDF product image not found', [
                    'product_id' => $product->id,
                    'part_no' => $product->part_no,
                    'file_name' => $relativePath,
                    'checked_paths' => $possiblePaths,
                ]);
            
                continue;
            }
            
            $realImagePath = realpath($imagePath);
    
            $allowedRoots = array_filter([
                $publicRoot,
                realpath('/home/mazingbusiness/public_html/public'),
                realpath(storage_path('app/public')),
            ]);
    
            $isAllowedPath = false;
    
            if ($realImagePath) {
                foreach ($allowedRoots as $root) {
                    if (
                        str_starts_with(
                            $realImagePath,
                            rtrim($root, DIRECTORY_SEPARATOR)
                            . DIRECTORY_SEPARATOR
                        )
                    ) {
                        $isAllowedPath = true;
                        break;
                    }
                }
            }
    
            if (
                !$realImagePath ||
                !$isAllowedPath ||
                !is_file($realImagePath) ||
                !is_readable($realImagePath)
            ) {
    
                \Log::warning('Order PDF product image not found', [
                    'product_id' => $product->id,
                    'part_no' => $product->part_no,
                    'file_name' => $relativePath,
                ]);
    
                continue;
            }
    
            /*
            |--------------------------------------------------------------------------
            | Convert Local Image Into Base64
            |--------------------------------------------------------------------------
            */
    
            try {
    
                $imageInfo = @getimagesize($realImagePath);
    
                if (!$imageInfo) {
    
                    \Log::warning('Order PDF invalid product image', [
                        'product_id' => $product->id,
                        'file_name' => $relativePath,
                    ]);
    
                    continue;
                }
    
                $mimeType = $imageInfo['mime'] ?? '';
    
                // Use image types supported by the PDF renderer.
                if (!in_array($mimeType, [
                    'image/jpeg',
                    'image/png',
                    'image/gif',
                ], true)) {
    
                    \Log::warning('Order PDF unsupported image type', [
                        'product_id' => $product->id,
                        'mime_type' => $mimeType,
                    ]);
    
                    continue;
                }
    
                $imageContent = file_get_contents(
                    $realImagePath
                );
    
                if ($imageContent === false) {
                    throw new \RuntimeException(
                        'Unable to read product image file.'
                    );
                }
    
                $productImages[$product->id] =
                    'data:' . $mimeType .
                    ';base64,' .
                    base64_encode($imageContent);
    
            } catch (\Throwable $e) {
    
                \Log::warning('Order PDF product image error', [
                    'product_id' => $product->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }
    
        /*
        |--------------------------------------------------------------------------
        | Existing PDF Content Blocks
        |--------------------------------------------------------------------------
        */
    
        $pdfType = 'order';
    
        $pdfContentService = new PdfContentService();
    
        $pdfContentBlock = $pdfContentService
            ->buildBlockForType($pdfType);
    
        /*
        |--------------------------------------------------------------------------
        | Generate PDF
        |--------------------------------------------------------------------------
        */
    
        $view = 'cart::proformainvoice';
    
        $pdf = PDF::loadView($view, [
            'order'           => $order,
            'client_address'  => $client_address,
            'font_family'     => $font_family,
            'direction'       => $direction,
            'text_align'      => $text_align,
            'not_text_align'  => $not_text_align,
            'pdfContentBlock' => $pdfContentBlock,
    
            // New variable for the Blade template.
            'productImages'   => $productImages,
    
        ], $config);
    
        /*
        |--------------------------------------------------------------------------
        | Save PDF
        |--------------------------------------------------------------------------
        */
    
        $fileName = 'order-' . $order->code . '.pdf';
    
        $directory = public_path('pdfs');
    
        if (!is_dir($directory)) {
            if (!mkdir($directory, 0755, true) && !is_dir($directory)) {
                throw new \RuntimeException(
                    'Unable to create PDF directory.'
                );
            }
        }
    
        $filePath = $directory .
            DIRECTORY_SEPARATOR .
            $fileName;
    
        $pdf->save($filePath);
    
        /*
        |--------------------------------------------------------------------------
        | Return Public PDF URL
        |--------------------------------------------------------------------------
        */
    
        $publicUrl = url('public/pdfs/' . $fileName);
    
        return $publicUrl;
    }

    private function generateStatementPdf($party_code, $dueAmount, $overdueAmount, $userData){
        // Set date range (financial year or custom range)
        $currentDate = date('Y-m-d');
        $currentMonth = date('m');
        $currentYear = date('Y');

        if ($currentMonth >= 4) {
            $form_date = date('Y-04-01'); // Start of financial year
            $to_date = date('Y-03-31', strtotime('+1 year')); // End of financial year
        } else {
            $form_date = date('Y-04-01', strtotime('-1 year')); // Previous year April
            $to_date = date('Y-03-31'); // Current year March
        }

        // Override with request date if present
        if (request()->has('from_date')) {
            $form_date = request()->from_date;
        }
        if (request()->has('to_date')) {
            $to_date = request()->to_date;
        }

        // Ensure 'to_date' doesn't exceed current date
        if ($to_date > $currentDate) {
            $to_date = $currentDate;
        }

        // Fetch data from address and user tables
        // $userData = DB::table('users')
        //     ->join('addresses', 'users.id', '=', 'addresses.user_id')
        //     ->where('addresses.acc_code', $party_code)
        //     ->select('users.*', 'addresses.statement_data', 'addresses.overdue_amount', 'addresses.due_amount', 'addresses.address', 'addresses.address_2', 'addresses.postal_code','addresses.dueDrOrCr','addresses.overdueDrOrCr')
        //     ->first();
        
        $userData = User::with('userAddress')
        ->whereHas('userAddress', function ($query) use ($party_code) {
            $query->where('acc_code', $party_code);
        })
        ->select('users.*')->first();
        // echo $statement_data = $userData->name ?? 'null'; die;
        // dd($userData->userAddress);
        if (!$userData) {
            return response()->json(['error' => 'User or address not found'], 404);
        }

        // Parse the statement data from the address table
        $statementData = json_decode($userData->userAddress->statement_data, true) ?? [];

        // Address details
        $address = $userData->userAddress->address ?? 'Address not found';
        $address_2 = $userData->userAddress->address_2 ?? '';
        $postal_code = $userData->userAddress->postal_code ?? '';

        // Variables to store balances
        $openingBalance = "0";
        $closingBalance = "0";
        $openDrOrCr = "";
        $closeDrOrCr = "";
        $overdueDrOrCr = 'Dr'; // Default to Dr

        // Calculate overdue and closing balances using Atanu's logic
        $overdueDateFrom = date('Y-m-d', strtotime('-' . $userData->credit_days . ' days'));
        $drBalanceBeforeOVDate = 0;
        $crBalanceBeforeOVDate = 0;

        foreach (array_reverse($statementData) as $transaction) {
            if ($transaction['ledgername'] != 'closing C/f...') {
                if (strtotime($transaction['trn_date']) > strtotime($overdueDateFrom)) {
                    $crBalanceBeforeOVDate += floatval($transaction['cramount']);
                } else {
                    $drBalanceBeforeOVDate += floatval($transaction['dramount']);
                    $crBalanceBeforeOVDate += floatval($transaction['cramount']);
                }
            }

            if (isset($transaction['ledgername']) && $transaction['ledgername'] == "Opening b/f...") {
                $openingBalance = ($transaction['dramount'] != "0.00") ? floatval($transaction['dramount']) : floatval($transaction['cramount']);
                $openDrOrCr = ($transaction['dramount'] != "0.00") ? "Dr" : "Cr";
            } elseif (isset($transaction['ledgername']) && $transaction['ledgername'] == "closing C/f...") {
                $closingBalance = ($transaction['dramount'] != "0.00") ? floatval($transaction['dramount']) : floatval($transaction['cramount']);
                $closeDrOrCr = ($transaction['dramount'] != "0.00") ? "Dr" : "Cr";
            }
        }

        // Calculate overdue amount
        $overdueAmount = $drBalanceBeforeOVDate - $crBalanceBeforeOVDate;
        if ($overdueAmount <= 0) {
            $overdueDrOrCr = 'Cr';
            $overdueAmount = 0;
        } else {
            $overdueDrOrCr = 'Dr';
        }

        // Prepare and generate the PDF
        $randomNumber = str_replace('.', '', microtime(true));
        $fileName = 'statement-' . $party_code . '-' . $randomNumber . '.pdf';

        // Load the Blade view for the PDF generation
        $pdf = $pdf = PDF::loadView('cart::statement_pdf', compact(
            'userData',
            'party_code',
            'statementData',
            'openingBalance',
            'openDrOrCr',
            'closingBalance',
            'closeDrOrCr',
            'form_date',
            'to_date',
            'overdueAmount',
            'overdueDrOrCr',
            'dueAmount',
            'address',     // Pass address details to the view
            'address_2',
            'postal_code'
        ))->save(public_path('statements/' . $fileName));

        // Return the public URL of the PDF
        return url('public/statements/' . $fileName);
        // return response()->json(['pdf_url' =>'https://mazingbusiness.com/mazing_business_react/public/statements/' . $fileName]);
    }

    private function paymentWithVirtualAddress($amount="", $billNumber="", $upi_id=""){
        $user = auth()->user();
        // Set MID, VPA, and other variables
        $mid = env('MERCHANT_ID');
        $vpa = env('VPA');
        $merchantName = 'Ace Tools Pvt Ltd';
        $terminalId = env('TERMINAL_ID');
        $api_url =  env('API_URL_VIRTUAL_ADDRESS_PAYMENT'). $mid;
        $merchantTranId = uniqid();
        // $upi_id = 'burhanuddinimani5@okicici';
        // $billNumber = "12345";
        // $amount = "0.01";
        // Payload to be encrypted
        // echo date('d/m/Y H:i A');die;
        $payload = json_encode([
            "payerVa" => trim($upi_id), // "burhanuddinimani5@okicici",
            "amount" => number_format($amount, 2, '.', ''),
            "note" => "collect pay request",
            "collectByDate" => date('d/m/Y H:i A'), // date('d/m/Y H:I A', strtotime('+1 day')),
            "merchantId" => $mid,
            "merchantName" => $merchantName,
            "subMerchantId" => '8702385',
            "subMerchantName" => $merchantName,
            "terminalId" => $terminalId,
            "merchantTranId" => $merchantTranId,
            "billNumber" => $billNumber
        ]);
    
        // Encrypt the payload
        $encrypted_payload = $this->encrypt_payload($payload, storage_path('pay/public/key/rsa_apikey.txt'));
        // echo $encrypted_payload; die;
        // Send API request
        $response = $this->send_api_request($api_url, $encrypted_payload);
        // Decrypt the response
        $decrypted_response = $this->decrypt_response($response, storage_path('pay/private/key/private_cer.pem'));
    
        // Handle response and generate UPI URL and QR code
        $response_data = json_decode($decrypted_response, true);
        // print_r($response_data);die; 
        if ($response_data['success'] == 'true') {
          $paymentHistoryData = array();
          $paymentHistoryData['user_id']=auth()->user()->id;
          $paymentHistoryData['party_code']=$user->party_code;
          $paymentHistoryData['bill_number']=$billNumber;
          $paymentHistoryData['merchantId']=$mid;
          $paymentHistoryData['subMerchantId']=$mid;
          $paymentHistoryData['terminalId']=$response_data['terminalId'];
          $paymentHistoryData['merchantTranId']=$merchantTranId;
          $paymentHistoryData['merchantName']=$merchantName;
          $paymentHistoryData['vpa']=$vpa;
          $paymentHistoryData['amount']=$amount;
          $paymentHistoryData['api_name']='UPI_ID';
          PaymentHistory::create($paymentHistoryData);
          $data = [
            'message'=> $response_data['message'],
            'merchantTranId'=> $merchantTranId
          ];
          return response()->json($data);
        }else{
          $msgArray = explode('|',$response_data['message']);
          if(isset($msgArray[1])){
            $data = [
              'message'=> $msgArray[1],
              'merchantTranId'=> 0
            ];
          }else{
            $data = [
              'message'=> $response_data['message'],
              'merchantTranId'=> 0
            ];
          }
          return response()->json($data);     
        }
    }

    private function checkValidOffer(){        
        $user = auth()->user();
        $user_id = auth()->user()->id;
        // print_r($user); die;
        $currentDate = now();
        $userDetails = User::with('get_addresses')->where('id',auth()->user()->id)->first();        
        $state_id = $userDetails->get_addresses[0]->state_id;

        $cartItems = Cart::where('user_id', auth()->user()->id)
        ->orWhere('customer_id', auth()->user()->id)
        ->where('is_manager_41', '0')
        ->get(['product_id', 'quantity', 'price'])
        ->groupBy('product_id');

        $cartProductIds = $cartItems->keys()->toArray();
        // Sum quantities for each product
        $cartQuantities = $cartItems->mapWithKeys(function ($items, $productId) {
            return [$productId => $items->sum('quantity')];
        })->toArray();
        // Prepare prices for each product (assuming all prices for a given product are the same)
        $cartItemPrice = $cartItems->mapWithKeys(function ($items, $productId) {
            return [$productId => $items->first()->price * $items->sum('quantity')]; // Use the price of the first item in the group
        })->toArray();
        
        $achiveOfferArray = array();
        
        $offers = Offer::with('offerProducts')
            ->where('status', 1)
            ->where(function ($query) use ($userDetails) {
                $query->where('manager_id', $userDetails->manager_id)
                    ->orWhereNull('manager_id');
            })            
            ->where(function ($query) use ($state_id) {
                $query->where('state_id', $state_id)
                    ->orWhereNull('state_id');
            })
            ->whereDate('offer_validity_start', '<=', $currentDate)
            ->whereDate('offer_validity_end', '>=', $currentDate)
            ->get()
            ->filter(function ($offer) use ($cartProductIds, $user_id, $cartQuantities,$cartItemPrice, &$achiveOfferArray) {
                $getLogedUserAppliedOfferCount = Order::where('user_id',$user_id)->where('applied_offer_id',$offer->id)->count();
                // echo $getLogedUserAppliedOfferCount;
                $getAppliedOfferCount = Order::where('applied_offer_id',$offer->id)->count();
                $validOfferFlag = 1;
                if($getLogedUserAppliedOfferCount>=$offer->per_user){
                    $validOfferFlag = 0;
                }elseif($getAppliedOfferCount>=$offer->max_uses){
                     $validOfferFlag = 0;
                }                
                $offerProductsArray = $offer->offerProducts->pluck('product_id')->toArray();

                if($validOfferFlag == 1){
                    if ($offer->offer_type == 1) {
                        // echo "Item Wise;";die;
                        // Logic for offer type ITEM WISE: Any one product must meet the minimum quantity
                        $offerProductsArray = $offer->offerProducts->pluck('product_id')->toArray();
                        $offerProductNames = $offer->offerProducts->pluck('name', 'product_id')->toArray();
                        if (!empty(array_intersect($offerProductsArray, $cartProductIds))) {
                            foreach ($offerProductsArray as $productId => $minQty) {
                                if (in_array($productId, $cartProductIds)) {
                                    $productName = $offerProductNames[$productId] ?? 'Product';
                                    if(isset($cartQuantities[$productId])){
                                        $minQty = $minQty - $cartQuantities[$productId];
                                    }
                                    $achiveOfferArray[] = "Add <b> $minQty </b> more of $productName to get OFFER ".$offer->offer_name;
                                    return false;
                                }else{
                                    return true;
                                }
                            }
                        }
                    }elseif ($offer->offer_type == 2) {
                        // Logic for offer type TOTAL
                        $offerProducts = $offer->offerProducts->pluck('min_qty', 'product_id')->toArray();
                        $offerProductNames = $offer->offerProducts->pluck('name')->toArray();
                        $offerValue = $offer->offer_value;
                        $offerSubTotal = 0;
                        if(count($offerProducts) > 0){
                            foreach ($offerProducts as $productId => $minQty) {
                                // Case 1 : Any offer product had added in cart and the subtotal will be >= offer_value and offer product should be greter than or equal then it will pass
                                // if (isset($cartQuantities[$productId]) && $cartQuantities[$productId] >= $minQty) {

                                // Edited Case 1 : Any offer product had added in cart and the subtotal will be >= offer_value then it will pass
                                if (isset($cartQuantities[$productId])) {    
                                    $offerSubTotal += $cartItemPrice[$productId];
                                }
                            }
                            if($offerSubTotal >= $offerValue){
                                return true;
                            }else{
                                if (!empty(array_intersect($offerProductsArray, $cartProductIds))) {
                                    $achiveOfferArray[]="Add more <b>₹".($offerValue-$offerSubTotal)."</b> on ".implode(', OR ',$offerProductNames)." to get OFFER <b>".$offer->offer_name."</b>";
                                }                              
                                return false;
                            }
                        }else{
                            // Case 2 : If the offer will be all over the subtotal ( there is no specific product)
                            if($offer->offer_value <= array_sum($cartItemPrice)){
                                return true;
                            }else{
                                $achiveOfferArray[]="Add more <b>₹".($offer->offer_value - array_sum($cartItemPrice))."</b> to get OFFER <b>".$offer->offer_name."</b>";
                                return true;
                            }
                        }                        
                        return false;
                    }elseif ($offer->offer_type == 3) {
                        $complementoryOfferFlag = 0;
                        // Logic for offer type COMPLEMENTARY
                        $offerProducts = $offer->offerProducts->pluck('min_qty', 'product_id')->toArray();
                        $offerProductNames = $offer->offerProducts->pluck('name', 'product_id')->toArray();
                        foreach ($offerProducts as $productId => $minQty) {
                            if (!isset($cartQuantities[$productId]) || $cartQuantities[$productId] < $minQty || !in_array($productId, $cartProductIds)) {
                                $productName = $offerProductNames[$productId] ?? 'Product';  // Get product name, fallback to 'Product' if not found
                                if (!empty(array_intersect($offerProductsArray, $cartProductIds))) {
                                    if(isset($cartQuantities[$productId])){
                                        $minQty = $minQty-$cartQuantities[$productId];
                                    }
                                    $achiveOfferArray[] = "Add <b>".$minQty."</b> more of ".$productName." to get OFFER <b>".$offer->offer_name."</b>";
                                    $complementoryOfferFlag = 1;
                                }
                            }
                        }
                        if($complementoryOfferFlag == 1){
                            return false;
                        }elseif(empty(array_intersect($offerProductsArray, $cartProductIds))){
                            return false;
                        }  
                    }
                }else{
                    return false;
                }                              
                return true; 
            })
            ->values();

            // $offers = $this->processProducts($offers);
            
        return ["offers" => $offers, "achiveOfferArray" => $achiveOfferArray];
    }

    private function processProducts($offers) {
        $user_warehouse_id="";
        $user_id="";
        foreach ($offers as $offer) {
            $offerProducts = $offer->offerProducts;
            foreach($offerProducts as $offerProduct){
                if($offerProduct->offer_price == '' OR $offerProduct->offer_price == '0'){
                    $price = $markup = $wmarkup = 0;
                    $user = auth()->user();
                    $discount = 0;
                    if ($user) {
                        $discount = $user->discount;
                    } else {
                        // echo "<script>console.log('User not logged in');</script>";
                    }
                    if(!is_numeric($discount) || $discount == 0) {
                        $discount = 20;
                    }
                    $product_mrp = Product::where('id', $offerProduct->product_id)->select('mrp')->first();
                    
                    $price = $product_mrp->mrp;
                    
                    if (!is_numeric($price)) {
                        $price = 0;
                    }

                    $price = $price * ((100 - $discount) / 100);
                    $offerProduct->offer_price = $price;
                    
                    // $price = $price * 131.6 / 100;
                    // $product->home_base_price = $price;
                }
            }            
        }
        // die;
        return $offers;
    }

    private function invoice_file_path_abandoned_cart($id,$random_number) {
    
      
        $font_family = "'Roboto','sans-serif'";
        $config = [];
        
        $cartItems = DB::table('users')
        ->leftJoin('carts', 'users.id', '=', 'carts.user_id')
        ->leftJoin('products', 'carts.product_id', '=', 'products.id')
        ->leftJoin('warehouses', 'users.warehouse_id', '=', 'warehouses.id')
        ->leftJoin('addresses', 'carts.address_id', '=', 'addresses.id')
        ->leftJoin('uploads', 'products.thumbnail_img', '=', 'uploads.id')
        ->select(
            'users.company_name',
            'users.phone',
            'users.manager_id',
            'users.party_code',
            'products.name as product_name',
            'products.part_no as part_no',
            'warehouses.name as warehouse_name',
            'carts.created_at',
            'carts.quantity',
            'carts.address_id',
            'carts.price',
            'carts.user_id',
            'carts.product_id',
            'addresses.address',
            'addresses.address_2',
            'addresses.city',
            'carts.id as cart_id',
            DB::raw('carts.quantity * carts.price as total')
        )
        ->where('carts.user_id', $id)
        ->get();

                // echo $cartItems->count();
                // die();

        $cartItemAddress = DB::table('users')
            ->join('carts', 'users.id', '=', 'carts.user_id')
            ->join('addresses', 'carts.address_id', '=', 'addresses.id') // Join with the addresses table
            ->where('carts.user_id', $id)  // Add the where condition
            ->select('carts.address_id', 'addresses.address', 'addresses.address_2') // Select specific columns
            ->first(); // Retrieve the first matching record

        // $logo="https://storage.googleapis.com/mazing/uploads/all/PH8lWzw1Qs3Z2QxgCOTYpdQe2DmP0GQHCSZaxXAk.png";       
        $logo = 'https://mazingbusiness.com/public/uploads/all/PH8lWzw1Qs3Z2QxgCOTYpdQe2DmP0GQHCSZaxXAk.png';
        $view          = 'pdf.unfilled_order';
        $direction     = 'ltr';
        $text_align    = 'left';
        $not_text_align= 'right';

        // example dompdf options (adjust as needed)
        $config = [
            'isHtml5ParserEnabled' => true,
            'isRemoteEnabled'      => true, // needed for remote image URLs like your $logo
            // 'dpi'                => 96,
            // 'defaultFont'        => 'DejaVu Sans',
        ];
        $randomNumber = str_replace('.', '', microtime(true));
        $fileName = 'statement-' . '-' . $randomNumber . '.pdf';
        $pdf_url = 'https://mazingbusiness.com/mazing_business_react/public/abandoned_cart_pdf/' . $fileName;
        $path = public_path('abandoned_cart_pdf');
        
        if (!file_exists($path)) {
            mkdir($path, 0775, true); // recursive create with permissions
        }

        $pdf = PDF::loadView($view, [
                'cart_items'     => $cartItems,
                'client_address' => $cartItemAddress,
                'logo'           => $logo,
                'font_family'    => $font_family ?? null,
                'direction'      => $direction,
                'text_align'     => $text_align,
                'not_text_align' => $not_text_align,
            ])
            ->setPaper('a4', 'portrait')   // optional; or 'letter'
            ->setOptions($config)         // <- apply options here
            ->save(public_path('abandoned_cart_pdf/' . $fileName));
        
        // return $pdf->download('unfilled-order.pdf'); // or ->stream()
        
        // $hashCode = substr(md5(uniqid($random_number, true)), 0, 8);
        // $fileName = 'abandoned_cart-' . '-' . $hashCode . '.pdf';
        // // $fileName = 'quotations-' . $newQuotationId . '.pdf';
        // $filePath = public_path('abandoned_cart_pdf/' . $fileName);
        // $pdf->save($filePath);

        // $publicUrl = url('public/abandoned_cart_pdf/' . $fileName);

        // echo $publicUrl;
        // die();

        // $fileName = 'statement-' . $randomNumber . '.pdf';
            
        //     $overdueAmount = $totalOverdueAmount;
        //     $dueAmount = $totalDueAmount;

        //     // Load the Blade view for the PDF generation
        //     $pdf = PDF::loadView('cart::statement_from_cart_pdf', compact(
        //         'userData',
        //         'statementArray',
        //         'from_date',
        //         'to_date',
        //         'overdueAmount',
        //         'overdueDrOrCr',
        //         'dueDrOrCr',
        //         'dueAmount'
        //     ))->save(public_path('abandoned_cart_pdf/' . $fileName));

        //     return ['pdf_url' =>'https://mazingbusiness.com/mazing_business_react/public/abandoned_cart_pdf/' . $fileName];

        return $pdf_url;
    }

    public function storedProcedure($request) : array{
        try {
            // $orders = DB::select(
            //     'CALL get_user_orders(?)',
            //     [$request->user_id]
            // );
            DB::statement('CALL calculate_order_total_ordered_product_count(?, @total, @total_product)', [
                $request->orderId,
            ]);
            $orders = DB::select('SELECT @total AS total, @total_product AS total_product');
            return $response =['res' => true, 'message' => 'Orders fetched successfully.', 'data' => $orders];
            // return response()->json([
            //     'success' => true,
            //     'message' => 'Orders fetched successfully.',
            //     'data' => $orders,
            // ]);
        } catch (Throwable $e) {
            return $response =['res' => false, 'message' => 'Stored procedure execution failed.','error' => $e->getMessage()];
        }
    }



}
