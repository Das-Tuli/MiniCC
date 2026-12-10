#include <stdio.h>
#include <string.h>
#include <stdlib.h>
#include <math.h>
#include <stdbool.h>

#define N 5
#define SQUARE(x) ((x) * (x))

enum Color { RED, GREEN = 5, BLUE };

typedef struct Point { int x, y; } Point;

struct Node { int data; struct Node *next; };

static int counter = 0;
double area(double r);

double area(double r) { return M_PI * r * r; }

struct Node *push(struct Node *head, int v) {
    struct Node *n = (struct Node *)malloc(sizeof(struct Node));
    n->data = v;
    n->next = head;
    return n;
}

int cmp(const void *a, const void *b) { return *(const int *)a - *(const int *)b; }

void print_matrix(int m[][3], int rows) {
    for (int i = 0; i < rows; i++) {
        for (int j = 0; j < 3; j++) printf("%d ", m[i][j]);
        printf("\n");
    }
}

int main(int argc, char *argv[]) {
    Point p = {1, 2};
    Point *pp = &p;
    pp->x += 10;
    int arr[N] = {5, 2, 9, 1, 7};
    qsort(arr, N, sizeof(int), cmp);
    int m[2][3] = {{1, 2, 3}, {4, 5, 6}};
    print_matrix(m, 2);
    struct Node *head = NULL;
    for (int i = 0; i < 3; i++) head = push(head, i);
    while (head != NULL) { struct Node *t = head; head = head->next; free(t); }
    char buf[64];
    strcpy(buf, "hello");
    strcat(buf, " world");
    bool ok = strlen(buf) > 3 && !(counter > 0);
    enum Color c = GREEN;
    unsigned long big = 1UL << 20;
    float f = 1.5f;
    int sq = SQUARE(4);
    long l = (long)f * 2;
    char ch = 'a' + 1;
    int x = 7, y = 3;
    x ^= y; y ^= x; x ^= y;
    do { x--; } while (x > 0);
    switch (c) { case RED: break; case GREEN: counter++; break; default: break; }
    printf("%d %d %.2f %d %d %s %lu %d %c\n", p.x, arr[0], area(2.0), ok, sq, buf, big, (int)l, ch);
    return 0;
}
