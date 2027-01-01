/**
 * Customer API shapes, from the JSON captured from a local Laravel at main
 * 82b1bb9 (docs/endpoint-map.md) and handoff 04. Optional (`?`) marks fields
 * the handoff says may be missing on an older backend. Money is always a
 * decimal string; the website never computes totals from these values.
 */
import type { Price } from '../money/money';

/** Many names are localized strings; order snapshots use `{ar, en}`. */
export type LocalizedText = string | { ar?: string | null; en?: string | null } | null;

export interface Pagination {
  current_page: number;
  per_page: number;
  total: number;
  last_page: number;
}

export interface IdName {
  id: number;
  name: string;
}

// ---- profile / context -------------------------------------------------------

export interface City {
  id: number;
  name: string;
  center_lat: string | number;
  center_lng: string | number;
  radius_km: string | number;
}

export interface Address {
  id: number;
  label: string | null;
  /** 2026-12-23: optional («المنطقة والشارع»); null when the customer gave none. */
  address_line: string | null;
  details: string | null;
  lat: number | string;
  lng: number | string;
  city: IdName | null;
  is_default: boolean;
}

export interface Profile {
  id: number;
  first_name: string | null;
  last_name: string | null;
  phone: string;
  email: string | null;
  email_verified: boolean;
  avatar_url: string | null;
  language: 'ar' | 'en' | string;
  account_status?: string;
  /** False while the management has blocked new orders for this account. */
  can_place_orders?: boolean;
  /** Days a deleted account can be restored. */
  recovery_days?: number;
  account_status_label?: string;
  profile_completed?: boolean;
  display_currency: { id: number; code: string } | null;
  selected_address: Address | null;
  delivery_city: IdName | null;
}

export interface CustomerContext {
  selected_address: Address | null;
  delivery_city: IdName | null;
  default_currency: {
    id: number;
    code: string;
    symbol: string | null;
    decimals: number;
    denomination?: string | null;
  } | null;
  display_currency: { id: number; code: string; exchange_rate?: string } | null;
}

export interface Currency {
  id: number;
  code: string;
  name: string;
  symbol: string | null;
  decimals: number;
  denomination?: string | null;
  exchange_rate?: string;
  is_default: boolean;
}

// ---- catalog -------------------------------------------------------------------

export interface StoreCategory {
  id: number;
  name: string;
  slug?: string;
  image_url: string | null;
}

export interface ProductCategory {
  id: number;
  name: string;
  slug?: string;
  image_url?: string | null;
  children?: ProductCategory[];
}

export interface StoreSummary {
  id: number;
  name: string;
  /** Identity: small cards, search, orders. */
  logo_url?: string | null;
  logo_thumb_url?: string | null;
  /** Cover picture: store page header and large cards; null = show the logo there. */
  image_url?: string | null;
  image_thumb_url?: string | null;
  plus_discount_percent?: string | number | null;
  categories?: IdName[];
}

export interface BranchSummary {
  id: number;
  name: string;
  address: string | null;
  lat?: number | string | null;
  lng?: number | string | null;
  store: StoreSummary;
  is_open_now: boolean;
  is_accepting_orders: boolean;
  min_order: Price | null;
  /** 2027-01-02 (additive): how this branch hands over an order. */
  fulfillment?: { delivery: boolean; pickup: boolean; estimated_preparation_minutes?: number | null };
}

export interface OpeningHour {
  day_of_week: number;
  opens_at: string;
  closes_at: string;
}

export interface BranchDetail extends BranchSummary {
  phone?: string | null;
  opening_hours?: OpeningHour[];
  product_categories?: IdName[];
}

export interface ProductOffer {
  id?: number;
  name?: string | null;
  price_after_offer?: Price | null;
  discount_type?: string;
  discount_value?: string | Price | null;
}

export interface ProductSummary {
  id: number;
  branch_product_id?: number;
  name: string;
  image_url: string | null;
  image_thumb_url?: string | null;
  categories?: IdName[];
  price: Price;
  offer: ProductOffer | null;
  is_available: boolean;
  requires_options?: boolean;
  /** Present in search results. */
  branch?: { id: number; name: string; store?: StoreSummary };
}

export interface OptionItem {
  id: number;
  name: string;
  max_quantity?: number;
  price_delta: Price;
  is_available?: boolean;
}

export interface OptionGroup {
  id: number;
  name: string;
  kind?: string;
  min_select: number;
  max_select: number;
  options: OptionItem[];
}

export interface ProductDetail extends ProductSummary {
  description: string | null;
  branch: { id: number; name: string; store: StoreSummary };
  option_groups: OptionGroup[];
}

export interface Slider {
  id: number;
  title: string | null;
  subtitle: string | null;
  image_url: string | null;
  action: string | null;
  store: { id: number; name: string; branch_id: number | null } | null;
}

export interface Offer {
  id: number;
  name: string | null;
  discount_type: 'percent' | 'fixed' | string;
  discount_value: string | Price;
  starts_at?: string | null;
  ends_at?: string | null;
  store: IdName | null;
  branch: { id: number; name?: string } | null;
  product: { id: number; name: string; image_url: string | null; image_thumb_url?: string | null } | null;
}

export interface Favorite {
  id: number;
  name: string;
  image_url: string | null;
  image_thumb_url?: string | null;
  store: IdName | null;
}

// ---- cart ----------------------------------------------------------------------

export interface CartOption {
  id: number;
  name: string;
  group?: string | null;
  quantity: number;
  unit_price_delta?: string | null;
  total_price_delta?: string | null;
}

export interface CartItem {
  id: number;
  product_id: number;
  name: string;
  image_url: string | null;
  image_thumb_url?: string | null;
  quantity: number;
  notes: string | null;
  is_available: boolean;
  options: CartOption[];
  currency?: string | null;
  base_unit_price?: string | null;
  options_unit_price?: string | null;
  unit_price?: string | null;
  line_subtotal?: string | null;
  offer_discount?: string | null;
  line_total?: string | null;
}

/** 2026-12-23: a product inside a store package (bundle). Names are localized strings in the catalog/cart. */
export interface PackageContent {
  product_id: number | null;
  name: LocalizedText | null;
  quantity: number;
  is_free: boolean;
  options: { id?: number; group?: LocalizedText | null; name: LocalizedText | null; quantity: number }[];
  image_url?: string | null;
  image_thumb_url?: string | null;
}

/** `GET branches/{id}/packages`: a package offered at a branch, sold as one item at its own price. */
export interface StorePackage {
  id: number;
  kind: 'package';
  name: string;
  description?: string | null;
  image_url: string | null;
  image_thumb_url?: string | null;
  price: Price;
  /** 2027-01-01 (additive): the comparison with the separate prices, stated by the server or null. */
  original_price?: Price | null;
  savings_amount?: Price | null;
  savings_percent?: string | null;
  is_available: boolean;
  unavailable_reason: string | null;
  stock_left: number | null;
  contents: PackageContent[];
  /** Present in `GET packages` (all restaurants) and in one package's details. */
  branch?: {
    id: number;
    name: string;
    is_open_now?: boolean;
    is_accepting_orders?: boolean;
    store: StoreSummary;
  };
}

/** `GET packages`: the packages of every restaurant of the delivery city. */
export interface RestaurantOffersPageData {
  packages: StorePackage[];
  pagination: Pagination;
  stores?: IdName[];
}

/** A package line in a cart (server-priced like product lines). */
export interface CartPackageLine {
  id: number;
  package_id: number;
  name: string | null;
  image_url: string | null;
  image_thumb_url?: string | null;
  quantity: number;
  notes: string | null;
  is_available: boolean;
  unavailable_reason: string | null;
  contents: PackageContent[];
  currency?: string | null;
  unit_price?: string | null;
  line_total?: string | null;
}

export interface DeliveryQuote {
  delivery_fee: string | null;
  delivery_fee_original?: string | null;
  plus_delivery_discount_percent?: string | number | null;
  plus_delivery_discount?: string | null;
  total: string;
}

export interface CartPreview {
  currency: string;
  subtotal: string;
  offer_discount: string | null;
  plus_discount: string | null;
  plus_discount_percent: string | number | null;
  free_delivery_available: boolean;
  free_delivery_applied: boolean;
  free_deliveries_remaining?: number | null;
  delivery_covered: boolean;
  /** Why not: `delivery_address_required`, `delivery_not_covered` or `delivery_not_offered`. */
  delivery_unavailable_reason?: string | null;
  meets_min_order?: boolean;
  delivery_fee: string | null;
  delivery_fee_original: string | null;
  plus_delivery_discount_percent: string | number | null;
  plus_delivery_discount: string | null;
  total: string;
  with_free_delivery?: DeliveryQuote | null;
  without_free_delivery?: DeliveryQuote | null;
}

/** 2027-01-02: self-pickup. Absent on an older server = delivery only. */
export type FulfillmentMethod = 'delivery' | 'pickup';

export interface PickupPlace {
  branch_id: number;
  branch_name: string | null;
  store_name: string | null;
  address: string | null;
  lat: number | null;
  lng: number | null;
  phone: string | null;
  estimated_preparation_minutes?: number | null;
}

/** The same cart collected at the restaurant: server totals without any delivery fee. */
export interface PickupQuote {
  currency: string;
  subtotal: string;
  offer_discount: string | null;
  plus_discount: string | null;
  delivery_fee: string;
  total: string;
  meets_min_order: boolean;
}

export interface CartFulfillment {
  methods: FulfillmentMethod[];
  pickup: (PickupPlace & { quote: PickupQuote | null }) | null;
}

export interface Cart {
  id: number;
  branch: { id: number; name: string; store: StoreSummary };
  items: CartItem[];
  /** 2026-12-23 (additive; older servers omit it). */
  packages?: CartPackageLine[];
  preview: CartPreview | null;
  issue: string | null;
  fulfillment?: CartFulfillment;
  updated_at?: string;
}

export interface AddCartItemInput {
  branch_id: number;
  product_id: number;
  quantity: number;
  options?: { id: number; quantity: number }[];
  notes?: string;
}

export interface CheckoutInput {
  /** Delivery only; a self-pickup order needs none. */
  address_id?: number;
  use_free_delivery?: boolean;
  fulfillment_method?: FulfillmentMethod;
  /** The branch the customer confirmed; refused when the cart belongs to another one. */
  pickup_branch_id?: number;
  /** The total on the customer's screen; the server refuses (409 `price_changed`) when its own differs. */
  expected_total?: string;
  notes?: string;
}

// ---- orders --------------------------------------------------------------------

export type OrderStatus =
  'pending' | 'accepted' | 'assigned' | 'picked_up' | 'driver_arrived' | 'delivered' | 'cancelled';

export interface OrderCurrency {
  code: string;
  symbol: string | null;
  decimals: number | null;
  denomination?: string | null;
}

export interface SavedRating {
  rating: number;
  comment: string | null;
  is_hidden?: boolean;
  updated_at?: string;
  driver_id?: number;
}

export interface OrderRatings {
  can_rate_order: boolean;
  can_rate_driver: boolean;
  order: SavedRating | null;
  driver: SavedRating | null;
}

export interface OrderItem {
  /** null for a package line (2026-12-23). */
  product_id: number | null;
  kind?: 'product' | 'package';
  package?: { id: number | null; contents: PackageContent[] } | null;
  name: LocalizedText;
  quantity: number;
  unit_price: string | null;
  line_total: string | null;
  notes: string | null;
  base_unit_price?: string | null;
  options_unit_price?: string | null;
  line_subtotal?: string | null;
  offer_discount?: string | null;
  offer?: { type?: string; percent?: string } | null;
  options: { group: LocalizedText; option: LocalizedText; quantity?: number; total_price_delta?: string | null }[];
}

export interface OrderAmounts {
  subtotal: string;
  offer_discount: string | null;
  plus_discount: string | null;
  plus_discount_percent: string | number | null;
  delivery_fee_original: string | null;
  delivery_fee: string | null;
  plus_delivery_discount_percent: string | number | null;
  plus_delivery_discount: string | null;
  free_delivery_applied: boolean;
  total: string;
}

export interface OrderPayment {
  method: string;
  method_label: LocalizedText;
  amount: string;
  status: string;
  status_label: string;
  collected?: string | null;
  reversed?: string | null;
  refunded?: string | null;
}

export interface StatusHistoryEntry {
  from: string | null;
  from_label?: string | null;
  to: string;
  to_label: string;
  at: string;
}

export interface CancellationRequest {
  status: string;
  status_label: string;
  note: string | null;
  admin_note: string | null;
  created_at: string;
}

export interface OrderPickup {
  stage: 'submitted' | 'confirmed' | 'preparing' | 'ready_for_pickup' | 'collected' | 'cancelled' | string;
  stage_label: string;
  location: PickupPlace | null;
  preparation_minutes: number | null;
  expected_ready_at: string | null;
  is_delayed: boolean;
  ready_at: string | null;
  collected_at: string | null;
  payment: { method: string; method_label: string; currency: string; amount_due: string; collect_cash: boolean };
  timeline: { key: string; label: string; done: boolean; at: string | null }[];
  server_time: string;
  /** Only in the order's details, while the order is open. */
  code?: string | null;
}

export interface Order {
  id: number;
  order_number: string;
  status: OrderStatus | string;
  status_label: string;
  type?: string;
  type_label?: string;
  fulfillment_method?: FulfillmentMethod;
  fulfillment_method_label?: string;
  pickup?: OrderPickup | null;
  scheduled_for: string | null;
  branch: { id: number; name: string; store: StoreSummary };
  currency: OrderCurrency;
  total: string;
  created_at: string;
  can_cancel: boolean;
  can_request_cancellation: boolean;
  ratings?: OrderRatings;
  // detailed only
  items?: OrderItem[];
  amounts?: OrderAmounts;
  payments?: OrderPayment[];
  refunds?: { amount: string; reason?: string; reason_label?: string; created_at: string }[];
  delivery?: {
    address: { label: string | null; line: string | null; details: string | null };
    lat: number | null;
    lng: number | null;
    distance_km?: number | string | null;
    notes: string | null;
  };
  driver?: { first_name: string; vehicle_type: string | null } | null;
  realtime_channel?: string | null;
  status_history?: StatusHistoryEntry[];
  cancellation?: {
    by?: string;
    by_label?: string;
    reason?: string | null;
    reason_label?: string | null;
    at: string;
  } | null;
  cancellation_requests?: CancellationRequest[];
}

// ---- wallet / payments -----------------------------------------------------------

export interface Wallet {
  currency: string;
  symbol: string | null;
  balance: string;
}

export interface WalletTransaction {
  id: number;
  type: string;
  type_label: string;
  direction: 'credit' | 'debit' | string;
  direction_label: string;
  currency: string;
  amount: string;
  balance_after: string;
  order_number: string | null;
  created_at: string;
}

export interface PaymentRecord {
  order_number: string;
  method: string;
  method_label: LocalizedText;
  currency: string;
  amount: string;
  status: string;
  status_label: string;
  collected?: string | null;
  reversed?: string | null;
  refunded?: string | null;
  paid_at: string | null;
}

export interface RefundRecord {
  order_number: string;
  currency: string;
  amount: string;
  reason: string;
  reason_label: string;
  credited_to: string;
  created_at: string;
}

// ---- PLUS ----------------------------------------------------------------------

export interface StoreDiscount {
  store: { id: number; name: LocalizedText };
  discount_type: 'percent' | 'fixed' | string;
  discount_value: string;
  max_discount: string | null;
  min_order: string | null;
}

export interface PlusPlan {
  id: number;
  code?: string;
  name: string;
  description: string | null;
  duration_days: number | null;
  free_deliveries_per_cycle: number | null;
  display_price: string | null;
  currency: string | null;
  delivery_discount_percent?: string | number | null;
  store_benefits: StoreDiscount[];
}

export interface PlusProgram {
  free_deliveries_per_cycle: number | null;
  delivery_discount_percent: string | number | null;
  subscription: { whatsapp_number: string | null; message: string | null; whatsapp_url: string | null } | null;
}

export interface PlusCycle {
  id?: number;
  number: number;
  status: string;
  status_label: string;
  plan_label?: string;
  starts_at: string;
  ends_at: string;
  free_deliveries_total: number;
  free_deliveries_used: number;
  free_deliveries_remaining: number;
  delivery_discount_percent: number | string | null;
  store_discounts: StoreDiscount[];
}

export interface PlusMembership {
  status: string;
  status_label: string;
  plan: IdName | null;
  next_plan: IdName | null;
  renewal_policy?: string;
  renewal_policy_label?: string;
  cancelled_at: string | null;
  current_cycle: PlusCycle | null;
  next_cycle: PlusCycle | null;
  past_cycles: PlusCycle[];
}

export interface PlusRequest {
  id: number;
  type: string;
  type_label: string;
  status: string;
  status_label: string;
  plan: { id?: number; name: string } | null;
  note: string | null;
  admin_note: string | null;
  created_at: string;
  reviewed_at: string | null;
}

export interface EligibleDiscounts {
  has_active_cycle: boolean;
  free_deliveries_remaining: number | null;
  discounts: StoreDiscount[];
  note: string | null;
}

// ---- notifications ---------------------------------------------------------------

export interface AppNotification {
  id: string;
  type: string;
  event: string | null;
  title: string | null;
  message: string | null;
  references: { order_id?: number; order_number?: string; [key: string]: unknown } | null;
  read_at: string | null;
  created_at: string;
}
