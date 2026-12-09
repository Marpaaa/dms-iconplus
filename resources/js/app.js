import './bootstrap';
import Alpine from 'alpinejs';
import { gsap } from 'gsap';
import { Chart, BarController, BarElement, CategoryScale, DoughnutController, ArcElement, LinearScale, Tooltip, Legend } from 'chart.js';

Chart.register(BarController, BarElement, CategoryScale, DoughnutController, ArcElement, LinearScale, Tooltip, Legend);

window.Alpine = Alpine;
window.gsap = gsap;

Alpine.start();

document.addEventListener('DOMContentLoaded', () => {
	gsap.from('[data-reveal]', {
		opacity: 0,
		y: 12,
		duration: 0.55,
		stagger: 0.06,
		ease: 'power2.out',
		clearProps: 'all',
	});

	document.querySelectorAll('[data-chart]').forEach((canvas) => {
		const config = JSON.parse(canvas.dataset.chart);
		new Chart(canvas, config);
	});

	document.querySelectorAll('[data-task-filter]').forEach((button) => {
		button.addEventListener('click', () => {
			const filter = button.dataset.taskFilter;
			document.querySelectorAll('[data-task-filter]').forEach((item) => {
				const active = item === button;
				item.setAttribute('aria-pressed', String(active));
				item.classList.toggle('bg-slate-950', active);
				item.classList.toggle('text-white', active);
				item.classList.toggle('bg-white', !active);
				item.classList.toggle('text-slate-600', !active);
			});
			document.querySelectorAll('[data-task-card]').forEach((card) => {
				card.hidden = filter !== 'all' && card.dataset.taskStatus !== filter;
			});
		});
	});

	document.querySelectorAll('[data-file-preview]').forEach((wrapper) => {
		const input = wrapper.querySelector('[data-file-input]');
		const cameraInput = wrapper.querySelector('[data-camera-input]');
		const selected = wrapper.querySelector('[data-file-selected]');
		const name = wrapper.querySelector('[data-file-name]');
		const image = wrapper.querySelector('[data-file-image]');
		const clear = wrapper.querySelector('[data-file-clear]');
		let previewUrl = null;

		if (!input || !selected || !name || !clear) return;

		const update = () => {
			if (previewUrl) {
				URL.revokeObjectURL(previewUrl);
				previewUrl = null;
			}

			const file = input.files?.[0];
			selected.classList.toggle('hidden', !file);
			selected.classList.toggle('flex', Boolean(file));

			if (!file) {
				if (image) {
					image.removeAttribute('src');
					image.classList.add('hidden');
				}
				name.textContent = '';
				return;
			}

			name.textContent = file.name;
			if (image && file.type.startsWith('image/')) {
				previewUrl = URL.createObjectURL(file);
				image.src = previewUrl;
				image.classList.remove('hidden');
			} else if (image) {
				image.removeAttribute('src');
				image.classList.add('hidden');
			}
		};

		input.addEventListener('change', update);
		cameraInput?.addEventListener('change', () => {
			if (!cameraInput.files?.length) return;

			const transfer = new DataTransfer();
			Array.from(cameraInput.files).forEach((file) => transfer.items.add(file));
			input.files = transfer.files;
			update();
		});
		clear.addEventListener('click', () => {
			input.value = '';
			if (cameraInput) cameraInput.value = '';
			update();
		});
	});

	document.querySelectorAll('form[data-loading-form]').forEach((form) => {
		form.addEventListener('submit', () => {
			const button = form.querySelector('[data-loading-button]');
			if (!button) return;

			button.disabled = true;
			button.textContent = button.dataset.loadingText || 'Menyimpan...';
		});
	});
});
