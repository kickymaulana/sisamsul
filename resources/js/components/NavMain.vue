<script setup lang="ts">
import type { Component } from "vue";
import { Link, usePage } from "@inertiajs/vue3";
import {
    SidebarGroup,
    SidebarGroupContent,
    SidebarMenu,
    SidebarMenuButton,
    SidebarMenuItem,
    SidebarMenuSub,
    SidebarMenuSubButton,
    SidebarMenuSubItem,
} from "@/components/ui/sidebar";

interface NavChild {
    title: string;
    url: string;
    root?: string;
    stage?: string;
}

interface NavItem {
    title: string;
    url?: string;
    icon?: Component;
    root?: string;
    children?: NavChild[];
}

defineProps<{
    items: NavItem[];
}>();

const page = usePage();

const isActive = (root?: string) => root
    ? root.startsWith("monitoring-paraf/")
        ? page.url.includes(`/${root}`)
        : page.component.startsWith(root)
    : false;
</script>

<template>
    <SidebarGroup>
        <SidebarGroupContent class="flex flex-col gap-2">
            <SidebarMenu>
                <SidebarMenuItem v-for="item in items" :key="item.title">
                    <SidebarMenuButton
                        v-if="item.children?.length"
                        :tooltip="item.title"
                        :is-active="item.children.some((child) => isActive(child.root))"
                    >
                        <component :is="item.icon" v-if="item.icon" />
                        <span>{{ item.title }}</span>
                    </SidebarMenuButton>
                    <SidebarMenuButton
                        v-else
                        :tooltip="item.title"
                        as-child
                        :is-active="isActive(item.root)"
                    >
                        <Link :href="item.url ?? '#'">
                            <component :is="item.icon" v-if="item.icon" />
                            <span>{{ item.title }}</span>
                        </Link>
                    </SidebarMenuButton>
                    <SidebarMenuSub v-if="item.children?.length">
                        <SidebarMenuSubItem v-for="child in item.children" :key="child.title">
                            <SidebarMenuSubButton as-child :is-active="isActive(child.root)">
                                <Link :href="child.url">
                                    <span>{{ child.title }}</span>
                                </Link>
                            </SidebarMenuSubButton>
                        </SidebarMenuSubItem>
                    </SidebarMenuSub>
                </SidebarMenuItem>
            </SidebarMenu>
        </SidebarGroupContent>
    </SidebarGroup>
</template>
