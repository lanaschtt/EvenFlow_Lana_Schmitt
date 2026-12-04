import { HttpErrorResponse } from '@angular/common/http';
import { CurrencyPipe, DatePipe } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { ActivatedRoute } from '@angular/router';
import { forkJoin, Observable } from 'rxjs';
import { EventItem, EventService, Registration } from './event.service';

@Component({
  selector: 'app-event-list',
  imports: [CurrencyPipe, DatePipe],
  template: `
    <h1>Événements à venir</h1>

    @if (paymentNotice(); as notice) {
      <p class="notice" role="status">{{ notice }}</p>
    }

    @if (actionError()) {
      <p class="error" role="alert">{{ actionError() }}</p>
    }

    @if (error()) {
      <p class="error" role="alert">{{ error() }}</p>
    } @else if (events() === null) {
      <p>Chargement…</p>
    } @else {
      <ul class="cards">
        @for (event of events(); track event.id) {
          <li class="card">
            <h2>{{ event.title }}</h2>
            <p>{{ event.startsAt | date: 'EEEE d MMMM y, HH:mm' }} · {{ event.location }}</p>
            <p>
              @if (event.priceCents > 0) {
                <strong>{{ event.priceCents / 100 | currency: 'EUR' }}</strong>
              } @else {
                Gratuit
              }
            </p>
            <p class="muted">
              @if (event.remainingPlaces === 0) {
                <strong>Complet</strong> · {{ event.capacity }} places
              } @else {
                {{ event.remainingPlaces }} place(s) restante(s) sur {{ event.capacity }}
              }
            </p>
            @if (registrationOf(event); as registration) {
              @if (registration.status === 'pending_payment') {
                <p><strong>⏳ Paiement en attente</strong></p>
                <p class="muted">
                  Place réservée jusqu'à {{ registration.expiresAt | date: 'HH:mm' }}.
                </p>
                @if (registration.checkoutUrl) {
                  <button type="button" (click)="pay(registration)">Payer maintenant</button>
                }
              } @else {
                <p>
                  <strong>✓ Inscrit</strong>
                  @if (registration.status === 'paid') {
                    <span class="muted"> · payé</span>
                  }
                </p>
                @if (registration.ticketId) {
                  <button type="button" (click)="downloadTicket(registration)">
                    Télécharger mon billet
                  </button>
                }
              }
              <button
                type="button"
                [disabled]="busyId() === event.id"
                (click)="cancel(event, registration)"
              >
                Annuler mon inscription
              </button>
            } @else {
              <button
                type="button"
                [disabled]="event.remainingPlaces === 0 || busyId() === event.id"
                (click)="register(event)"
              >
                S'inscrire
              </button>
            }
          </li>
        } @empty {
          <li>Aucun événement pour le moment.</li>
        }
      </ul>
    }
  `,
})
export class EventList {
  private readonly service = inject(EventService);

  protected readonly events = signal<EventItem[] | null>(null);
  protected readonly registrations = signal<Registration[]>([]);
  protected readonly error = signal<string | null>(null);
  protected readonly actionError = signal<string | null>(null);
  protected readonly busyId = signal<number | null>(null);
  protected readonly paymentNotice = signal<string | null>(null);

  constructor() {
    // Retour de Stripe Checkout : /events?payment=success ou ?payment=cancelled
    const payment = inject(ActivatedRoute).snapshot.queryParamMap.get('payment');
    if (payment === 'success') {
      // Seul le webhook Stripe confirme le paiement : on attend que l'API ait reçu l'information.
      this.paymentNotice.set('Paiement reçu. Confirmation de votre inscription en cours…');
    } else if (payment === 'cancelled') {
      this.paymentNotice.set(
        'Paiement annulé. Votre place reste réservée quelques minutes : vous pouvez payer depuis la liste ci-dessous.',
      );
    }
    this.reload(payment === 'success' ? 10 : 0);
  }

  protected registrationOf(event: EventItem): Registration | undefined {
    return this.registrations().find((r) => r.event === `/api/events/${event.id}`);
  }

  protected register(event: EventItem): void {
    this.run(event, this.service.register(event.id), (registration) => {
      // Événement payant : direction la page de paiement Stripe.
      if (registration.checkoutUrl) {
        this.pay(registration);
        return true;
      }
      return false;
    });
  }

  protected pay(registration: Registration): void {
    if (registration.checkoutUrl) {
      window.location.assign(registration.checkoutUrl);
    }
  }

  protected downloadTicket(registration: Registration): void {
    if (!registration.ticketId) {
      return;
    }
    this.actionError.set(null);
    this.service.downloadTicket(registration.ticketId).subscribe({
      next: (pdf) => {
        const url = URL.createObjectURL(pdf);
        const link = document.createElement('a');
        link.href = url;
        link.download = 'billet-eventflow.pdf';
        link.click();
        URL.revokeObjectURL(url);
      },
      error: (err: HttpErrorResponse) =>
        this.actionError.set(
          err.status === 409
            ? 'Votre billet est en cours de préparation, réessayez dans quelques instants.'
            : 'Téléchargement du billet impossible.',
        ),
    });
  }

  protected cancel(event: EventItem, registration: Registration): void {
    this.run(event, this.service.cancel(registration.id));
  }

  /** Exécute une action, puis recharge la liste (places restantes et inscriptions) sans recharger la page. */
  private run<T>(
    event: EventItem,
    action: Observable<T>,
    redirected: (result: T) => boolean = () => false,
  ): void {
    this.busyId.set(event.id);
    this.actionError.set(null);
    action.subscribe({
      next: (result) => {
        if (redirected(result)) {
          return;
        }
        this.busyId.set(null);
        this.reload();
      },
      error: (err: HttpErrorResponse) => {
        this.busyId.set(null);
        this.actionError.set(err.error?.detail ?? "L'action a échoué, réessayez plus tard.");
        // La liste a pu changer entre-temps (dernière place prise par quelqu'un d'autre) : on rafraîchit.
        this.reload();
      },
    });
  }

  /** Recharge la liste. `retries` : nouvelles tentatives tant qu'un paiement attend la confirmation du webhook. */
  private reload(retries = 0): void {
    forkJoin({
      events: this.service.list(),
      registrations: this.service.myRegistrations(),
    }).subscribe({
      next: ({ events, registrations }) => {
        this.events.set(events);
        this.registrations.set(registrations);
        const waiting = registrations.some((r) => r.status === 'pending_payment');
        if (retries > 0 && waiting) {
          setTimeout(() => this.reload(retries - 1), 2000);
        } else if (this.paymentNotice()?.startsWith('Paiement reçu')) {
          this.paymentNotice.set(
            waiting
              ? 'Paiement reçu, la confirmation tarde : rechargez la page dans un instant.'
              : 'Paiement confirmé, votre inscription est validée.',
          );
        }
      },
      error: () =>
        this.error.set("Impossible de charger les événements. L'API est-elle démarrée ?"),
    });
  }
}
