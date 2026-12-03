<script setup lang="ts">
import AuthenticatedLayout from "@/Layouts/AuthenticatedLayout.vue";
import { Head, Link, router } from "@inertiajs/vue3";
import { Button } from "@/components/ui/button";
import { Card, CardContent, CardHeader, CardTitle } from "@/components/ui/card";
import { Input } from "@/components/ui/input";
import { Badge } from "@/components/ui/badge";
import { Table, TableBody, TableCell, TableHead, TableHeader, TableRow } from "@/components/ui/table";
import { IconEye, IconFileCheck, IconSearch, IconX } from "@tabler/icons-vue";
import { ref, watch } from "vue";

defineOptions({ layout: AuthenticatedLayout });

const props = defineProps<{
    list_formulir: {
        data: Array<{
            id: number;
            factory: { id: number; code: string; name: string };
            sampel: { kode_sample: string; customer: string; model: string };
            size: string;
            qty_sampel_kirim: number;
            running_ke: number;
            tanggal_permintaan: string;
            status: "Draft" | "Proses" | "Selesai" | "Ditolak";
            fqc_qc_name: string | null;
            fqc_spv_name: string | null;
        }>;
        links: Array<{ url: string | null; label: string; active: boolean }>;
        from: number | null;
        to: number | null;
        total: number;
        current_page: number;
    };
    filters: { search?: string };
    stage: "sarah" | "fqc_spv" | "afrida" | "parinton";
    title: string;
}>();

const search = ref(props.filters.search || "");
let timeout: ReturnType<typeof setTimeout>;

const routeName = () => {
    if (props.stage === "sarah") return "monitoring.paraf.sarah";
    if (props.stage === "fqc_spv") return "monitoring.paraf.fqc";
    if (props.stage === "afrida") return "monitoring.paraf.afrida";
    return "monitoring.paraf.parinton";
};

watch(search, (value) => {
    clearTimeout(timeout);
    timeout = setTimeout(() => {
        router.get(route(routeName()), { search: value }, { preserveState: true, replace: true });
    }, 500);
});

const clearSearch = () => {
    search.value = "";
};

const getStatusVariant = (status: string) => {
    if (status === "Selesai") return "default";
    if (status === "Proses") return "secondary";
    if (status === "Ditolak") return "destructive";
    return "outline";
};

const formatDate = (dateString: string) => {
    if (!dateString) return "-";
    return new Date(dateString).toLocaleDateString("id-ID", {
        day: "2-digit",
        month: "short",
        year: "numeric",
    });
};

const cleanLabel = (label: string) => {
    if (label.includes("Previous")) return "Sebelumnya";
    if (label.includes("Next")) return "Selanjutnya";
    return label;
};
</script>

<template>
    <Head :title="title" />

    <div class="flex flex-col gap-4 p-4 pt-4 md:p-8">
        <Card class="border-none shadow-sm">
            <CardHeader class="flex flex-col items-start justify-between gap-4 pb-6 md:flex-row md:items-center">
                <div class="flex items-center gap-2">
                    <div class="rounded-lg bg-primary/10 p-2">
                        <IconFileCheck class="size-5 text-primary" />
                    </div>
                    <CardTitle class="text-xl font-bold uppercase italic tracking-tight">
                        {{ title }}
                    </CardTitle>
                </div>

                <div class="relative w-full md:w-72">
                    <IconSearch class="absolute left-3 top-1/2 size-4 -translate-y-1/2 text-muted-foreground" />
                    <Input v-model="search" placeholder="Cari kode, model, atau customer..." class="pl-10 pr-10" />
                    <button v-if="search" @click="clearSearch" class="absolute right-3 top-1/2 -translate-y-1/2 text-muted-foreground hover:text-foreground">
                        <IconX class="size-4" />
                    </button>
                </div>
            </CardHeader>

            <CardContent>
                <div class="rounded-md border bg-card">
                    <Table>
                        <TableHeader>
                            <TableRow class="bg-muted/50 hover:bg-muted/50">
                                <TableHead>Status</TableHead>
                                <TableHead>Pabrik</TableHead>
                                <TableHead>Kode Sample</TableHead>
                                <TableHead>Model</TableHead>
                                <TableHead>Customer</TableHead>
                                <TableHead>Paraf Sarah</TableHead>
                                <TableHead>Paraf SPV FQC</TableHead>
                                <TableHead>Size / Qty</TableHead>
                                <TableHead>Tgl Permintaan</TableHead>
                                <TableHead class="text-right">Aksi</TableHead>
                            </TableRow>
                        </TableHeader>
                        <TableBody>
                            <TableRow v-if="list_formulir.data.length === 0">
                                <TableCell colspan="10" class="h-24 text-center italic text-muted-foreground">
                                    Tidak ada formulir yang belum diparaf.
                                </TableCell>
                            </TableRow>
                            <TableRow v-for="item in list_formulir.data" :key="item.id">
                                <TableCell>
                                    <Badge :variant="getStatusVariant(item.status)" class="text-[10px] font-bold uppercase">
                                        {{ item.status }}
                                    </Badge>
                                </TableCell>
                                <TableCell><Badge variant="outline">{{ item.factory.code }}</Badge></TableCell>
                                <TableCell class="font-mono text-xs font-bold text-primary">{{ item.sampel.kode_sample }}</TableCell>
                                <TableCell class="font-mono text-xs font-bold text-primary">{{ item.sampel.model }}</TableCell>
                                <TableCell class="font-medium">{{ item.sampel.customer }}</TableCell>
                                <TableCell class="text-sm">{{ item.fqc_qc_name ?? "-" }}</TableCell>
                                <TableCell class="text-sm">{{ item.fqc_spv_name ?? "-" }}</TableCell>
                                <TableCell>
                                    <div class="flex flex-col">
                                        <span class="text-sm font-semibold">{{ item.size }}</span>
                                        <span class="text-[10px] text-muted-foreground">{{ item.qty_sampel_kirim }} Pcs (Run: {{ item.running_ke }})</span>
                                    </div>
                                </TableCell>
                                <TableCell class="text-sm">{{ formatDate(item.tanggal_permintaan) }}</TableCell>
                                <TableCell class="text-right">
                                    <Button variant="ghost" size="icon" as-child class="size-8">
                                        <Link :href="route('persetujuan.manager.show', item.id)">
                                            <IconEye class="size-4 text-primary" />
                                        </Link>
                                    </Button>
                                </TableCell>
                            </TableRow>
                        </TableBody>
                    </Table>
                </div>

                <div class="mt-6 flex flex-col items-center justify-between gap-4 md:flex-row">
                    <p class="text-xs font-medium text-muted-foreground">
                        Menampilkan {{ list_formulir.from ?? 0 }} - {{ list_formulir.to ?? 0 }} dari {{ list_formulir.total }} formulir
                    </p>
                    <nav class="flex items-center gap-1">
                        <template v-for="(link, key) in list_formulir.links" :key="key">
                            <Button v-if="link.url === null" variant="outline" size="sm" disabled class="h-8 px-3 text-xs opacity-50" v-html="cleanLabel(link.label)" />
                            <Button v-else as-child variant="outline" size="sm" class="h-8 px-3 text-xs shadow-sm" :class="{ 'bg-primary text-primary-foreground hover:bg-primary/90': link.active }">
                                <Link :href="link.url" v-html="cleanLabel(link.label)" />
                            </Button>
                        </template>
                    </nav>
                </div>
            </CardContent>
        </Card>
    </div>
</template>
