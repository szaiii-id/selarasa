<script setup lang="ts">
import { computed, ref } from 'vue';
import { useShiftStore } from '@/features/shift/stores/shiftStore';
import AlertBanner from '@/shared/components/common/AlertBanner.vue';
import ProductCatalog from '@/features/cashier/components/ProductCatalog.vue';
import CartPanel from '@/features/cashier/components/CartPanel.vue';
import { useNoticeQueue } from '@/features/cashier/composables/useNoticeQueue';
import { formatCurrency } from '@/shared/utils/currency';
import type { CartItem, Product } from '@/features/cashier/types/cashier';

const shiftStore = useShiftStore();
const { activeNotice, showNotice, dismissNotice } = useNoticeQueue();

// ==========================================
// DUMMY PRODUCTS & CATEGORIES DATA
// ==========================================
const categories = ['All', 'Coffee', 'Non-Coffee', 'Food', 'Snack'];

const dummyProducts: Product[] = [
  { id: 1, name: 'Espresso', price: 15000, category: 'Coffee', stock: 50 },
  { id: 2, name: 'Cafe Latte', price: 25000, category: 'Coffee', stock: 30 },
  { id: 3, name: 'Matcha Frappe', price: 28000, category: 'Non-Coffee', stock: 20 },
  { id: 4, name: 'Special Fried Rice', price: 35000, category: 'Food', stock: 15 },
  { id: 5, name: 'French Fries', price: 18000, category: 'Snack', stock: 40 },
  { id: 6, name: 'Americano', price: 18000, category: 'Coffee', stock: 45 },
  { id: 7, name: 'Red Velvet Latte', price: 26000, category: 'Non-Coffee', stock: 25 },
  { id: 8, name: 'Seafood Fried Noodles', price: 38000, category: 'Food', stock: 10 },
];

// ==========================================
// CART & NOTE STATE
// ==========================================
const cart = ref<CartItem[]>([]);
const orderNote = ref<string>('');

const cartTotal = computed(() =>
  cart.value.reduce((total, item) => total + item.price * item.qty, 0),
);

// ==========================================
// ACTIONS
// ==========================================
const addToCart = (product: Product) => {
  // If grace period is exhausted during overtime, block adding new items
  if (shiftStore.shiftStatus === 'overtime' && shiftStore.hasUsedGracePeriod) {
    showNotice(
      'Shift time has ended! You cannot process new transactions. Please click End Shift above.',
      'error',
    );
    return;
  }

  const existingItem = cart.value.find((item) => item.id === product.id);
  if (existingItem) {
    existingItem.qty++;
  } else {
    cart.value.push({ ...product, qty: 1 });
  }
};

const removeFromCart = (index: number) => {
  cart.value.splice(index, 1);
};

const incrementQty = (index: number) => {
  const item = cart.value[index];
  if (item) item.qty++;
};

const decrementQty = (index: number) => {
  const item = cart.value[index];
  if (!item) return;

  if (item.qty > 1) {
    item.qty--;
  } else {
    removeFromCart(index);
  }
};

const clearCart = () => {
  cart.value = [];
  orderNote.value = '';
};

const checkout = () => {
  if (cart.value.length === 0) return;

  // ==========================================
  // OVERTIME & GRACE PERIOD LOGIC
  // ==========================================
  let isGraceTransaction = false;
  if (shiftStore.shiftStatus === 'overtime') {
    if (!shiftStore.hasUsedGracePeriod) {
      shiftStore.isFinishingOvertimeTransaction = true;
      shiftStore.hasUsedGracePeriod = true;
      isGraceTransaction = true;
      showNotice(
        'Warning: Your shift time has ended! The system allows this 1 final transaction. After this, you must perform an End Shift.',
        'warning',
      );
    } else {
      showNotice(
        'Shift time has ended! You cannot process new transactions. Please click End Shift above.',
        'error',
      );
      return;
    }
  }

  // Simulate payment process
  const noteText = orderNote.value ? `Note: ${orderNote.value}` : '';
  const totalText = formatCurrency(cartTotal.value);

  // Reset cart after 'payment'
  clearCart();

  showNotice(
    `Payment of ${totalText} processed.${noteText ? ` ${noteText}` : ''} (Simulation successful)`,
    'success',
  );

  // End Shift reminder if this was the final grace period transaction
  if (isGraceTransaction) {
    shiftStore.isFinishingOvertimeTransaction = false;
    showNotice('Final transaction completed. The End Shift screen will open automatically.', 'warning');
  }
};
</script>

<template>
  <div class="h-full flex flex-col lg:flex-row gap-6 animate-fade-in absolute inset-0 pb-6 pr-4 lg:pr-6">
    <ProductCatalog
      :products="dummyProducts"
      :categories="categories"
      :cart="cart"
      :is-locked="shiftStore.shiftStatus === 'overtime' && shiftStore.hasUsedGracePeriod"
      @add="addToCart"
    >
      <template #banners>
        <!-- IN-APP NOTICE (replaces browser alert()) -->
        <div v-if="activeNotice" class="mx-5 mt-5 shrink-0">
          <AlertBanner
            :message="activeNotice.message"
            :type="activeNotice.type"
            dismissible
            @dismiss="dismissNotice"
          />
        </div>

        <!-- RED OVERTIME BANNER (Appears if shift has ended) -->
        <div
          v-if="shiftStore.shiftStatus === 'overtime'"
          class="mx-5 mt-5 p-4 bg-error/10 border border-error/20 text-error rounded-xl shadow-sm flex items-start gap-4 shrink-0"
        >
          <svg aria-hidden="true" class="w-6 h-6 text-error mt-0.5 shrink-0" fill="none" viewBox="0 0 24 24" stroke="currentColor">
            <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
          </svg>
          <div>
            <h3 class="font-bold text-error">Shift Time Ended!</h3>
            <p class="text-sm mt-1">Your shift time has ended. Perform <strong>End Shift</strong> immediately from the top menu to balance the cash drawer.</p>
          </div>
        </div>
      </template>
    </ProductCatalog>

    <CartPanel
      v-model:note="orderNote"
      :items="cart"
      :total="cartTotal"
      :checkout-disabled="shiftStore.shiftStatus === 'overtime' && shiftStore.hasUsedGracePeriod"
      @remove="removeFromCart"
      @increment="incrementQty"
      @decrement="decrementQty"
      @clear="clearCart"
      @checkout="checkout"
    />
  </div>
</template>

<style scoped>
.animate-fade-in {
  animation: fadeIn 0.4s ease-out forwards;
}
@keyframes fadeIn {
  from { opacity: 0; transform: translateY(8px); }
  to { opacity: 1; transform: translateY(0); }
}

/* Use absolute positioning to ensure Home content fully occupies the <main> area in Layout */
.absolute {
  position: absolute;
}
.inset-0 {
  top: 0;
  right: 0;
  bottom: 0;
  left: 0;
}
</style>
