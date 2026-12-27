import { createApp, defineComponent, h } from 'vue'
import { createPinia } from 'pinia'
import piniaPluginPersistedstate from 'pinia-plugin-persistedstate'

import './assets/main.css'

import App from '@shared/App.vue'
import OfflineOverlayHost from '@/features/offline/components/OfflineOverlayHost.vue'
import { useOfflineStore } from '@/features/offline/stores/offlineStore'
import router from './router'

const Root = defineComponent({
  name: 'PosRoot',
  setup() {
    return () => [h(App), h(OfflineOverlayHost)]
  },
})

async function bootstrap() {
  const app = createApp(Root)
  const pinia = createPinia()

  pinia.use(piniaPluginPersistedstate)

  app.use(pinia)

  const offlineStore = useOfflineStore(pinia)
  await offlineStore.initialize()

  app.use(router)
  app.mount('#app')
}

void bootstrap()
