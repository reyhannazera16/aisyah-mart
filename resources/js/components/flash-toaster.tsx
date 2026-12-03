import { type SharedData } from '@/types';
import { router, usePage } from '@inertiajs/react';
import { useEffect } from 'react';
import { Toaster, toast } from 'sonner';

/** Menampilkan pesan sukses/gagal dari server sebagai toast. */
export function FlashToaster() {
    const { flash } = usePage<SharedData>().props;

    useEffect(() => {
        if (flash?.success) toast.success(flash.success);
        if (flash?.error) toast.error(flash.error);
        if (flash?.warning) toast.warning(flash.warning, { duration: 10000 });
    }, [flash]);

    useEffect(() => {
        // Error tak terduga (403/419/500) dari request Inertia → tampilkan pesan yang mudah dipahami
        return router.on('invalid', (event) => {
            const status = event.detail.response.status;
            const messages: Record<number, string> = {
                403: 'Anda tidak memiliki izin untuk melakukan tindakan ini.',
                404: 'Data tidak ditemukan atau sudah dihapus.',
                419: 'Sesi Anda kedaluwarsa. Muat ulang halaman lalu coba lagi.',
                429: 'Terlalu banyak permintaan. Tunggu sebentar lalu coba lagi.',
                500: 'Terjadi kesalahan di server. Coba lagi atau hubungi administrator.',
            };
            if (messages[status]) {
                event.preventDefault();
                toast.error(messages[status]);
            }
        });
    }, []);

    return <Toaster richColors position="top-right" closeButton />;
}
