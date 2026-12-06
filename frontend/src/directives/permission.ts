import { watch, type Directive, type DirectiveBinding } from 'vue';
import { useAuthStore } from '@/stores/auth';

export type PermissionValue = string | string[] | undefined | null;

interface PermissionDirectiveState {
  placeholder: Comment;
  value: PermissionValue;
  requireAll: boolean;
  stopWatch?: () => void;
}

const elementStateMap = new WeakMap<HTMLElement, PermissionDirectiveState>();

function hasAccess(value: PermissionValue, requireAll: boolean): boolean {
  const authStore = useAuthStore();
  return authStore.hasPermission(value, requireAll);
}

function syncElementVisibility(el: HTMLElement, state: PermissionDirectiveState): void {
  const allowed = hasAccess(state.value, state.requireAll);
  if (allowed) {
    if (!el.parentNode && state.placeholder.parentNode) {
      state.placeholder.parentNode.replaceChild(el, state.placeholder);
    }
  } else if (el.parentNode) {
    el.parentNode.replaceChild(state.placeholder, el);
  }
}

export const permissionDirective: Directive<HTMLElement, PermissionValue> = {
  mounted(el: HTMLElement, binding: DirectiveBinding<PermissionValue>) {
    const authStore = useAuthStore();
    const state: PermissionDirectiveState = {
      placeholder: document.createComment('v-permission'),
      value: binding.value,
      requireAll: Boolean(binding.modifiers.all),
    };

    state.stopWatch = watch(
      () => [authStore.permissions, authStore.user?.is_platform_admin] as const,
      () => {
        syncElementVisibility(el, state);
      },
    );

    elementStateMap.set(el, state);
    syncElementVisibility(el, state);
  },

  updated(el: HTMLElement, binding: DirectiveBinding<PermissionValue>) {
    const state = elementStateMap.get(el);
    if (!state) {
      return;
    }
    state.value = binding.value;
    state.requireAll = Boolean(binding.modifiers.all);
    syncElementVisibility(el, state);
  },

  beforeUnmount(el: HTMLElement) {
    const state = elementStateMap.get(el);
    if (!state) {
      return;
    }
    state.stopWatch?.();
    if (state.placeholder.parentNode) {
      state.placeholder.parentNode.removeChild(state.placeholder);
    }
    elementStateMap.delete(el);
  },
};

export default permissionDirective;
