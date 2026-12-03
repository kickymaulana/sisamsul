<script setup>
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue'
import { Head, router, useForm } from '@inertiajs/vue3'
import { reactive } from 'vue'

const props = defineProps({ list_factories: Array, list_users: Array, departments: Array, responsibilities: Array })
const create = useForm({ code: '', name: '' })
const edits = reactive(Object.fromEntries(props.list_factories.map(factory => [factory.id, {
  members: factory.users.map(user => ({ user_id: user.id, departemen_id: user.pivot.departemen_id })),
  assignments: factory.assignments.map(item => ({ user_id: item.user_id, responsibility: item.responsibility })),
}])))
const labels = { qc: 'QC', fqc_spv: 'Supervisor FQC', qc_manager: 'QC Manager', factory_manager: 'Factory Manager' }
const save = (id) => router.put(route('factories.update', id), edits[id], { preserveScroll: true })
</script>

<template>
  <Head title="Konfigurasi Pabrik" />
  <AuthenticatedLayout>
    <section class="space-y-6 p-6">
      <h1 class="text-xl font-semibold">Konfigurasi Pabrik</h1>
      <p>Admin mengatur akses dan penanggung jawab. Admin tidak dapat menerima tugas atau menandatangani formulir. Pilih akun nyata; jangan membuat akun berdasarkan perkiraan nama.</p>
      <div v-for="(error, key) in $page.props.errors" :key="key" class="text-red-600">{{ error }}</div>
      <form class="flex gap-2" @submit.prevent="create.post(route('factories.store'))">
        <input v-model="create.code" placeholder="Kode pabrik" required class="rounded border p-2" />
        <input v-model="create.name" placeholder="Nama pabrik" required class="rounded border p-2" />
        <button class="rounded border p-2" :disabled="create.processing">Tambah Pabrik</button>
      </form>
      <article v-for="factory in list_factories" :key="factory.id" class="space-y-3 rounded border p-4">
        <h2 class="font-semibold">{{ factory.code }} — {{ factory.name }}</h2>
        <h3>Keanggotaan</h3>
        <div v-for="(member, index) in edits[factory.id].members" :key="index" class="flex gap-2">
          <select v-model="member.user_id" class="rounded border p-2">
            <option v-for="user in list_users" :key="user.id" :value="user.id">{{ user.name }} (#{{ user.id }})</option>
          </select>
          <select v-model="member.departemen_id" class="rounded border p-2">
            <option :value="null">Tanpa departemen</option>
            <option v-for="dept in departments.filter(item => item.factory_id === null || item.factory_id === factory.id)" :key="dept.id" :value="dept.id">{{ dept.nama }}</option>
          </select>
          <button @click="edits[factory.id].members.splice(index, 1)">Hapus anggota</button>
        </div>
        <button class="rounded border p-2" @click="edits[factory.id].members.push({ user_id: null, departemen_id: null })">Tambah anggota</button>
        <h3>Penanggung jawab</h3>
        <p v-for="responsibility in responsibilities.filter(value => !edits[factory.id].assignments.some(item => item.responsibility === value))" :key="responsibility" class="text-amber-700">{{ labels[responsibility] }} belum dikonfigurasi. Pilih anggota dan peran sesuai.</p>
        <div v-for="(assignment, index) in edits[factory.id].assignments" :key="index" class="flex gap-2">
          <select v-model="assignment.responsibility" class="rounded border p-2">
            <option v-for="responsibility in responsibilities" :key="responsibility" :value="responsibility">{{ labels[responsibility] }}</option>
          </select>
          <select v-model="assignment.user_id" class="rounded border p-2">
            <option v-for="user in list_users.filter(item => edits[factory.id].members.some(member => member.user_id === item.id))" :key="user.id" :value="user.id">{{ user.name }} (#{{ user.id }})</option>
          </select>
          <button @click="edits[factory.id].assignments.splice(index, 1)">Hapus penanggung jawab</button>
        </div>
        <button class="rounded border p-2" @click="edits[factory.id].assignments.push({ user_id: null, responsibility: 'qc' })">Tambah penanggung jawab</button>
        <button class="ml-2 rounded bg-primary p-2 text-primary-foreground" @click="save(factory.id)">Simpan {{ factory.code }}</button>
      </article>
    </section>
  </AuthenticatedLayout>
</template>
