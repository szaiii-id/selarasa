import type { Component } from 'vue';
import { createRouter, createWebHistory, type RouteRecordRaw } from 'vue-router';
import AuthLayout from '@shared/layouts/AuthLayout.vue';
import KdsLayout from '@/layouts/KdsLayout.vue';
import PosLayout from '@/layouts/PosLayout.vue';
import Login from '@/pages/Login.vue';
import Home from '@/pages/cashier/Home.vue';
import { useAuthStore } from '@/shared/stores/authStore';
import { useShiftStore } from '@/features/shift/stores/shiftStore';

declare module 'vue-router' {
  interface RouteMeta {
    layout?: Component;
    requiresAuth?: boolean;
    requiresShift?: boolean;
    public?: boolean;
    allowedRoles?: ('admin' | 'manager' | 'inventory' | 'cashier' | 'kitchen')[];
  }
}

const routes: RouteRecordRaw[] = [
  {
    path: '/pay/:token',
    name: 'PublicPayLink',
    component: () => import('@/pages/public/PayLinkPage.vue'),
    meta: {
      public: true,
    },
  },
  {
    path: '/order/:token',
    name: 'PublicSelfOrder',
    component: () => import('@/pages/public/SelfOrderPage.vue'),
    meta: {
      public: true,
    },
  },
  {
    path: '/login',
    name: 'Login',
    component: Login,
    meta: { 
      layout: AuthLayout 
    }
  },
  {
    path: '/shift',
    component: () => import('@/layouts/ShiftLayout.vue'),
    meta: { 
      requiresAuth: true 
    },
    children: [
      {
        path: 'open',
        name: 'OpenShift',
        component: () => import('@/pages/shift/OpenShiftIndex.vue'),
      }
    ]
  },
  {
    path: '/home',
    component: PosLayout,
    meta: { 
      requiresAuth: true,
      requiresShift: true
    },
    children: [
      {
        path: '',
        name: 'Home',
        component: Home,
      }
    ]
  },
  {
    path: '/tables',
    component: PosLayout,
    meta: {
      requiresAuth: true,
      requiresShift: true
    },
    children: [
      {
        path: '',
        name: 'Tables',
        component: () => import('@/pages/dining/TablesPage.vue'),
      }
    ]
  },
  {
    path: '/kds',
    component: KdsLayout,
    meta: {
      requiresAuth: true,
      allowedRoles: ['admin', 'manager', 'cashier', 'kitchen'],
    },
    children: [
      {
        path: '',
        name: 'Kds',
        component: () => import('@/pages/kds/KdsPage.vue'),
      }
    ]
  },
  {
    path: '/',
    redirect: '/home'
  },
  {
    path: '/:pathMatch(.*)*',
    redirect: '/login'
  }
];

const router = createRouter({
  history: createWebHistory(import.meta.env.BASE_URL),
  routes,
});

/**
 * Global navigation guard to secure routes, manage session state,
 * and ensure active cashier shifts.
 */
router.beforeEach(async (to) => {
  // Public payment-link and self-order pages are outside staff auth/shift state.
  if (to.meta.public) {
    return true;
  }

  const authStore = useAuthStore();
  const shiftStore = useShiftStore();
  
  if (!authStore.isSessionChecked) {
    await authStore.fetchUser();
  }

  const isAuthenticated = authStore.isAuthenticated;

  if (to.meta.requiresAuth && !isAuthenticated) {
    return { name: 'Login' };
  }

  const role = authStore.user?.role;

  if (to.name === 'Login' && isAuthenticated) {
    return { name: role === 'kitchen' ? 'Kds' : 'Home' };
  }

  if (to.meta.allowedRoles && role && !to.meta.allowedRoles.includes(role)) {
    return role === 'kitchen' ? { name: 'Kds' } : { name: 'Login' };
  }

  // Kitchen accounts are kiosk-only; they never need a cashier shift.
  if (isAuthenticated && role === 'kitchen' && to.meta.requiresShift) {
    return { name: 'Kds' };
  }

  if (isAuthenticated && to.name === 'OpenShift' && role === 'kitchen') {
    return { name: 'Kds' };
  }

  if (to.meta.requiresShift && isAuthenticated) {
    if (shiftStore.currentShift === null) {
      await shiftStore.fetchCurrentShift();
    }

    // Keep the cashier on the POS layout while a force-close message is
    // waiting to be shown/dismissed; otherwise the banner would never render.
    if (!shiftStore.currentShift && !shiftStore.systemMessage) {
      return { name: 'OpenShift' };
    }
  }

  if (to.name === 'OpenShift' && isAuthenticated) {
    if (shiftStore.currentShift === null) {
      await shiftStore.fetchCurrentShift();
    }
    
    if (shiftStore.currentShift) {
      return { name: 'Home' };
    }
  }

  return true;
});

export default router;