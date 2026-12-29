import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import BankGrid from '@/Components/Catalog/BankGrid';
import { Head } from '@inertiajs/react';

export default function Index({ auth }) {
    return (
        <AuthenticatedLayout user={auth.user}>
            <Head title="Banco de imágenes" />
            <div className="py-6">
                <div className="max-w-7xl mx-auto sm:px-6 lg:px-8 space-y-4">
                    <div>
                        <h1 className="text-2xl font-bold text-gray-900 dark:text-white">Banco de imágenes</h1>
                        <p className="mt-0.5 text-sm text-gray-500 dark:text-gray-400">
                            Todas las fotos de tus productos y del sitio. Para usar una en un producto, abre el producto → Fotos → «Elegir del banco».
                        </p>
                    </div>
                    <BankGrid
                        renderItem={(img) => (
                            <figure key={img.path} className="rounded-xl overflow-hidden border border-gray-200 dark:border-slate-700 bg-white dark:bg-slate-900">
                                <a href={img.url} target="_blank" rel="noreferrer">
                                    <img src={img.url} alt={img.name} loading="lazy" className="w-full aspect-square object-cover" />
                                </a>
                                <figcaption className="p-2 text-[11px] text-gray-600 dark:text-gray-300">
                                    <span className="line-clamp-2">{img.name}{img.color ? ` · ${img.color}` : ''}</span>
                                    <a href={img.url} download className="text-violet-600 underline">Descargar</a>
                                </figcaption>
                            </figure>
                        )}
                    />
                </div>
            </div>
        </AuthenticatedLayout>
    );
}
