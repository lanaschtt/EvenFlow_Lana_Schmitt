import { HttpErrorResponse } from '@angular/common/http';
import { DatePipe } from '@angular/common';
import { Component, inject, signal } from '@angular/core';
import { forkJoin, Observable } from 'rxjs';
import { EventItem, EventService, Registration } from './event.service';

@Component({
  selector: 'app-event-list',
  imports: [DatePipe],
  template: `
    <h1>Événements à venir</h1>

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
            <p class="muted">
              @if (event.remainingPlaces === 0) {
                <strong>Complet</strong> · {{ event.capacity }} places
              } @else {
                {{ event.remainingPlaces }} place(s) restante(s) sur {{ event.capacity }}
              }
            </p>
            @if (registrationOf(event); as registration) {
              <p><strong>✓ Inscrit</strong></p>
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

  constructor() {
    this.reload();
  }

  protected registrationOf(event: EventItem): Registration | undefined {
    return this.registrations().find((r) => r.event === `/api/events/${event.id}`);
  }

  protected register(event: EventItem): void {
    this.run(event, this.service.register(event.id));
  }

  protected cancel(event: EventItem, registration: Registration): void {
    this.run(event, this.service.cancel(registration.id));
  }

  /** Exécute une action, puis recharge la liste (places restantes et inscriptions) sans recharger la page. */
  private run(event: EventItem, action: Observable<unknown>): void {
    this.busyId.set(event.id);
    this.actionError.set(null);
    action.subscribe({
      next: () => {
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

  private reload(): void {
    forkJoin({
      events: this.service.list(),
      registrations: this.service.myRegistrations(),
    }).subscribe({
      next: ({ events, registrations }) => {
        this.events.set(events);
        this.registrations.set(registrations);
      },
      error: () =>
        this.error.set("Impossible de charger les événements. L'API est-elle démarrée ?"),
    });
  }
}
