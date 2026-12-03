<script setup lang="ts">
import AppSidebar from "@/components/AppSidebar.vue"
import SiteHeader from "@/components/SiteHeader.vue"
import { SidebarInset, SidebarProvider } from "@/components/ui/sidebar"
import { toast } from 'vue-sonner'
import { Toaster } from '@/components/ui/sonner'
import { computed, onUnmounted, watch } from 'vue'
import { Link, router, usePage } from '@inertiajs/vue3'
import 'vue-sonner/style.css'

const page = usePage()
const isAdmin = computed(() => (page.props.auth as any)?.roles?.includes('admin'))
const factories = computed(() => (page.props.factories ?? []) as Array<{ id: number; code: string }>)
const selectFactory = (event: Event) => {
  const value = (event.target as HTMLSelectElement).value
  if (isAdmin.value) {
    router.post(route('factories.switch'), { factory_id: value })
  } else {
    router.get(window.location.pathname, { factory_id: value }, { preserveState: false })
  }
}
const removeFactoryHeaderListener = router.on('before', (event) => {
  if (isAdmin.value && page.props.factory_context) {
    event.detail.visit.headers['X-Factory-Id'] = String(page.props.factory_context)
  }
})
onUnmounted(removeFactoryHeaderListener)
const flashSuccess = computed(() => page.props.flash.success)
console.log(flashSuccess.value)

// Watch perubahan pada flash message dari Laravel
watch(
  () => page.props.flash,
  (flash: any) => {
    if (flash?.success) {
      toast.success('Berhasil!', {
        description: flash.success,
      })
    }

    if (flash?.error) {
      toast.error('Terjadi Kesalahan', {
        description: flash.error,
      })
    }
  },
  { deep: true, immediate: true }
)
</script>

<template>
  <SidebarProvider
    :style="{
      '--sidebar-width': 'calc(var(--spacing) * 72)',
      '--header-height': 'calc(var(--spacing) * 12)',
    }"
  >
    <AppSidebar variant="inset" />

    <SidebarInset>
      <SiteHeader />
      <div class="flex items-center gap-3 border-b px-4 py-2">
        <label for="factory-context">Pabrik</label>
        <select id="factory-context" class="rounded border p-1" :value="isAdmin ? page.props.factory_context : page.props.filters?.factory_id ?? ''" @change="selectFactory">
          <option v-if="!isAdmin" value="">Semua pabrik saya</option>
          <option v-for="factory in factories" :key="factory.id" :value="factory.id">{{ factory.code }}</option>
        </select>
        <Link v-if="isAdmin" :href="route('factories.index')" class="underline">Konfigurasi Pabrik</Link>
      </div>

      <main class="flex flex-1 flex-col @container/main">
        <slot />
        <Toaster position="top-right"/>
      </main>

    </SidebarInset>
  </SidebarProvider>
</template>
